<?php

namespace Tests\RealProcess\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

/**
 * The live installation's processes: one web front, real queue workers and a
 * cron loop, each in its own process group with its output in a log file.
 *
 * Nothing here runs a job or a handler in this process. Situations start and
 * kill processes, wait for conditions and read what the processes left behind.
 */
final class LiveInstallation
{
    public const CADENCE_SECONDS_FAST = 5;

    /** @var array<string, LiveProcess> */
    private array $processes = [];
    private string $logDir;
    private int $once = 0;
    private bool $shutdownRegistered = false;

    /** @param array<string, mixed> $config the decoded LIVE_CONFIG */
    public function __construct(
        private readonly string $scratchDir,
        private readonly string $configPath,
        private array $config,
        private readonly int $webPort,
        private float $cadenceSeconds = self::CADENCE_SECONDS_FAST,
    ) {
        $this->logDir = $scratchDir . '/logs';
        @mkdir($this->logDir, 0700, true);
        $this->registerShutdown();
    }

    /** Replace the configuration (and cadence) once the database it points at exists. @param array<string, mixed> $config */
    public function useConfig(array $config, ?float $cadenceSeconds = null): void
    {
        $this->config = $config;
        if ($cadenceSeconds !== null) {
            $this->cadenceSeconds = $cadenceSeconds;
        }
    }

    public function scratchDir(): string
    {
        return $this->scratchDir;
    }

    public function webUrl(): string
    {
        return "http://127.0.0.1:{$this->webPort}";
    }

    public function ledgerPath(): string
    {
        return (string) $this->config['ledger_path'];
    }

    // ------------------------------------------------------------------
    // Processes
    // ------------------------------------------------------------------

    public function start(string ...$names): void
    {
        foreach ($names as $name) {
            $process = $this->processes[$name] ??= $this->build($name);
            $process->start();
        }

        if (in_array('web', $names, true)) {
            $this->waitUntil(fn () => $this->webAnswers(), 30, 'the web front answers requests');
        }
    }

    public function kill(string $name, int $signal = SIGKILL): void
    {
        $this->processes[$name]?->kill($signal);
    }

    public function restart(string $name): void
    {
        $this->kill($name);
        $this->start($name);
    }

    /** Kill every process, then start them all again. */
    public function restartAll(): void
    {
        $names = array_keys($this->processes);
        foreach ($this->processes as $process) {
            $process->kill();
        }
        foreach ($names as $name) {
            $this->start($name);
        }
    }

    /** SIGKILL every process group and wait until each is empty. */
    public function stopAll(): void
    {
        foreach ($this->processes as $process) {
            $process->kill();
        }
        $deadline = microtime(true) + 10;
        foreach ($this->processes as $process) {
            while ($process->groupAlive() && microtime(true) < $deadline) {
                @posix_kill(-$process->pgid(), SIGKILL);
                usleep(50_000);
            }
        }
    }

    public function isRunning(string $name): bool
    {
        return isset($this->processes[$name]) && $this->processes[$name]->isRunning();
    }

    public function pid(string $name): int
    {
        return $this->processes[$name]?->pid() ?? 0;
    }

    /** @return array<string, int> process name => process group id */
    public function processGroups(): array
    {
        $groups = [];
        foreach ($this->processes as $name => $process) {
            $groups[$name] = $process->pgid();
        }

        return $groups;
    }

    public function log(string $name): string
    {
        return isset($this->processes[$name]) ? $this->processes[$name]->log() : '';
    }

    /** @return array<string, string> process name => log file path */
    public function logPaths(): array
    {
        $paths = [];
        foreach ($this->processes as $name => $process) {
            $paths[$name] = $process->logPath;
        }

        return $paths;
    }

    // ------------------------------------------------------------------
    // Waiting and reading
    // ------------------------------------------------------------------

    /** Poll every 250 ms (or `$intervalSeconds`); on timeout fail with the description and the tail of every log. */
    public function waitUntil(callable $condition, float $seconds, string $what, float $intervalSeconds = 0.25): void
    {
        $deadline = microtime(true) + $seconds;
        while (true) {
            if ($condition()) {
                return;
            }
            if (microtime(true) >= $deadline) {
                Assert::fail("Timed out after {$seconds}s waiting for: {$what}\n" . $this->logTails());
            }
            usleep((int) round($intervalSeconds * 1_000_000));
        }
    }

    /**
     * Wait for a ledger line `<mark> <run> <call> <ms>` naming the call id.
     *
     * @return array{mark: string, run: string, call: string, at_ms: int}
     */
    public function waitForLedger(string $mark, string $callId, float $seconds = 120): array
    {
        $found = null;
        $this->waitUntil(function () use ($mark, $callId, &$found) {
            foreach ($this->ledger() as $line) {
                if ($line['mark'] === $mark && $line['call'] === $callId) {
                    $found = $line;

                    return true;
                }
            }

            return false;
        }, $seconds, "ledger line '{$mark}' for call '{$callId}'");

        return $found;
    }

    /** @return list<array{mark: string, run: string, call: string, at_ms: int}> */
    public function ledger(): array
    {
        $path = $this->ledgerPath();
        $lines = [];
        foreach ((is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : []) ?: [] as $line) {
            $parts = explode(' ', $line);
            if (count($parts) === 4) {
                $lines[] = ['mark' => $parts[0], 'run' => $parts[1], 'call' => $parts[2], 'at_ms' => (int) $parts[3]];
            }
        }

        return $lines;
    }

    /**
     * Unix times (seconds, fractional) at which the cron ticks' own output
     * shows the command running.
     *
     * @return list<float>
     */
    public function commandStarts(string $command): array
    {
        $starts = [];
        foreach (explode("\n", $this->log('cron')) as $line) {
            if (str_contains($line, $command) && preg_match('/^(\d+\.\d+) tick\d+ /', $line, $m)) {
                $starts[] = (float) $m[1];
            }
        }

        return $starts;
    }

    /** Wait until a cron tick shows `$command` running; returns the time it was seen. */
    public function waitForCommandStart(string $command, float $seconds = 120, int $after = 0): float
    {
        $seen = 0.0;
        $this->waitUntil(function () use ($command, $after, &$seen) {
            $starts = $this->commandStarts($command);
            if (count($starts) > $after) {
                $seen = $starts[$after];

                return true;
            }

            return false;
        }, $seconds, "a cron tick running {$command}");

        return $seen;
    }

    // ------------------------------------------------------------------
    // Probes and one-off runs
    // ------------------------------------------------------------------

    /** Queue a job that a worker of `$queue` takes; returns the probe id. */
    public function dispatchProbeJob(string $queue): string
    {
        $id = bin2hex(random_bytes(4));
        app('queue')->connection('database')->pushOn($queue, new ProbeJob($id, $this->scratchDir));

        return $id;
    }

    public function probeTaken(string $id): bool
    {
        return is_file($this->scratchDir . '/probe-' . $id);
    }

    /**
     * Run `live-app.php <argv>` once, to its end, in this installation's
     * configuration with some values replaced.
     *
     * @param list<string>         $argv
     * @param array<string, mixed> $configOverrides
     */
    public function runOnce(array $argv, array $configOverrides = []): Process
    {
        $path = $this->scratchDir . '/live-config-once-' . (++$this->once) . '.json';
        file_put_contents($path, json_encode($configOverrides + $this->config, JSON_THROW_ON_ERROR));

        $process = new Process(
            array_merge([PHP_BINARY, __DIR__ . '/bin/live-app.php'], $argv),
            dirname(__DIR__, 3),
            ['LIVE_CONFIG' => $path] + $this->environment(),
        );
        $process->setTimeout(90);
        $process->run();

        return $process;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function build(string $name): LiveProcess
    {
        $app = __DIR__ . '/bin/live-app.php';
        $timeout = (int) ($this->config['config']['llm-client.resume.stream_job_timeout_seconds'] ?? 600);
        $log = $this->logDir . '/' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) . '.log';

        $command = match (true) {
            $name === 'web' => [PHP_BINARY, '-S', "127.0.0.1:{$this->webPort}", __DIR__ . '/bin/live-web.php'],
            $name === 'cron' => [PHP_BINARY, __DIR__ . '/bin/live-cron.php', (string) $this->cadenceSeconds],
            str_starts_with($name, 'worker:') => [
                PHP_BINARY, $app, 'queue:work', 'database',
                '--queue=' . explode('#', substr($name, 7))[0],
                '--sleep=1', '--tries=1', "--timeout={$timeout}",
            ],
            default => throw new \InvalidArgumentException("unknown live process: {$name}"),
        };

        return new LiveProcess($name, $command, $log, $this->environment(), dirname(__DIR__, 3));
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        return [
            'LIVE_CONFIG' => $this->configPath,
            'APP_URL' => $this->webUrl(),
            'PHP_CLI_SERVER_WORKERS' => '4',
        ];
    }

    private function webAnswers(): bool
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$this->webPort}", $errno, $error, 0.5);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private function logTails(): string
    {
        $out = [];
        foreach ($this->processes as $name => $process) {
            $lines = explode("\n", trim($process->log()));
            $out[] = "--- {$name} (last 15 lines) ---\n" . implode("\n", array_slice($lines, -15));
        }

        return implode("\n", $out);
    }

    private function registerShutdown(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function(function (): void {
            foreach ($this->processes as $process) {
                $pgid = $process->pgid();
                if ($pgid > 0 && $process->groupAlive()) {
                    @posix_kill(-$pgid, SIGKILL);
                }
            }
        });
    }
}
