<?php

namespace Tests\RealProcess\Support;

use PHPUnit\Framework\SkippedWithMessageException;

/**
 * Control class of the model stand-in (`bin/stand-in-model.php`, run under
 * `php -S`, four workers, in its own process group).
 *
 * An outage is real: the process group is SIGKILLed, so connections are
 * refused, and the server comes back on the same port after the outage.
 */
final class StandInModel
{
    private LiveProcess $process;
    private string $dir;
    private int $port;
    private string $scenarioPath;
    private string $logPath;
    /** @var list<array{down_at: float, up_at: float|null, seconds: int|null, marker: string|null}> */
    private array $outages = [];
    private int $generation = 0;

    public function __construct(string $scratchDir, private readonly string $token = '')
    {
        $this->dir = $scratchDir . '/model';
        @mkdir($this->dir, 0700, true);
        $this->scenarioPath = $this->dir . '/scenario.json';
        $this->logPath = $this->dir . '/requests.jsonl';
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException("no free port: {$error}");
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    public function start(LiveScenario|array|null $scenario = null): self
    {
        $this->setScenario($scenario ?? LiveScenario::new());
        $this->port = self::freePort();
        file_put_contents($this->logPath, '');
        $this->spawn(0);
        $this->waitUntilAnswering(15);

        return $this;
    }

    public function setScenario(LiveScenario|array $scenario): void
    {
        $rules = $scenario instanceof LiveScenario ? $scenario->toArray() : $scenario;
        file_put_contents($this->scenarioPath, json_encode($rules, JSON_THROW_ON_ERROR));
    }

    public function url(): string
    {
        return "http://127.0.0.1:{$this->port}/v1/chat/completions";
    }

    public function baseUrl(): string
    {
        return "http://127.0.0.1:{$this->port}";
    }

    public function port(): int
    {
        return $this->port;
    }

    public function logPath(): string
    {
        return $this->logPath;
    }

    /**
     * Outage: connections are refused from now until `$seconds` have passed,
     * then the server answers again on the same port. Does not block.
     */
    public function stopFor(int $seconds): void
    {
        $this->down($seconds);
    }

    /** An outage that lasts until restart() is called. */
    public function stopUntilRestart(): void
    {
        $this->down(null);
    }

    public function restart(): void
    {
        if ($this->process->isRunning()) {
            $this->process->kill();
        }
        $this->spawn(0);
        $this->waitUntilAnswering(20);
    }

    public function stop(): void
    {
        if (isset($this->process)) {
            $this->process->kill();
        }
    }

    public function isRunning(): bool
    {
        return isset($this->process) && $this->process->isRunning();
    }

    public function process(): ?LiveProcess
    {
        return $this->process ?? null;
    }

    /**
     * @return list<array<string, mixed>> the request log: at, stream, assistant_tool_turns, matched_rule, status,
     *                                    plus last_tool_result and body_text for assertions on what the model was shown
     */
    public function requests(): array
    {
        if (!is_file($this->logPath)) {
            return [];
        }
        $rows = [];
        foreach (file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return list<array{down_at: float, up_at: float|null}> */
    public function outages(): array
    {
        $this->observeRecoveries();

        $result = [];
        foreach ($this->outages as $outage) {
            $result[] = ['down_at' => $outage['down_at'], 'up_at' => $outage['up_at']];
        }

        return $result;
    }

    /** Answer 503 to every chat request for $seconds (unused by the outage situations). */
    public function respondWith503For(int $seconds): void
    {
        $scenario = is_file($this->scenarioPath) ? (json_decode((string) file_get_contents($this->scenarioPath), true) ?: []) : [];
        $scenario['unavailable_until'] = microtime(true) + $seconds;
        file_put_contents($this->scenarioPath, json_encode($scenario));
    }

    private function down(?int $seconds): void
    {
        $downAt = microtime(true);
        $this->process->kill();
        $marker = $seconds === null ? null : $this->dir . '/up-' . (++$this->generation) . '.ts';
        $this->outages[] = ['down_at' => $downAt, 'up_at' => null, 'seconds' => $seconds, 'marker' => $marker];
        if ($seconds !== null) {
            $this->spawn($seconds, $marker);
        }
    }

    /**
     * Start the server after `$delay` seconds through a wrapper that retries
     * the bind for up to five seconds (the port may sit in TIME_WAIT) and
     * writes a marker file with the moment it starts listening.
     */
    private function spawn(int $delay, ?string $marker = null): void
    {
        $php = escapeshellarg(PHP_BINARY);
        $address = escapeshellarg("127.0.0.1:{$this->port}");
        $router = escapeshellarg(__DIR__ . '/bin/stand-in-model.php');
        $failed = escapeshellarg($this->dir . '/bind-failed');
        $stamp = $marker !== null ? 'date +%s.%N > ' . escapeshellarg($marker) . ';' : '';
        $script = "sleep {$delay}; {$stamp} i=0; while [ \$i -lt 25 ]; do {$php} -S {$address} {$router}; "
            . "if [ \$? -eq 0 ]; then exit 0; fi; i=\$((i+1)); sleep 0.2; done; echo bind-failed > {$failed}";

        $this->process = new LiveProcess(
            'stand-in:model',
            ['sh', '-c', $script],
            $this->dir . '/server.log',
            [
                'PHP_CLI_SERVER_WORKERS' => '4',
                'STAND_IN_SCENARIO' => $this->scenarioPath,
                'STAND_IN_LOG' => $this->logPath,
            ],
        );
        $this->process->start();
    }

    private function observeRecoveries(): void
    {
        foreach ($this->outages as $i => $outage) {
            if ($outage['up_at'] !== null || $outage['marker'] === null) {
                continue;
            }
            if (is_file($this->dir . '/bind-failed')) {
                throw new SkippedWithMessageException('the stand-in could not reclaim its port');
            }
            if (is_file($outage['marker'])) {
                $stamp = (float) trim((string) file_get_contents($outage['marker']));
                if ($stamp > 0) {
                    $this->outages[$i]['up_at'] = $stamp;
                }
            }
        }
    }

    private function waitUntilAnswering(float $seconds): void
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if (is_file($this->dir . '/bind-failed')) {
                throw new SkippedWithMessageException('the stand-in could not reclaim its port');
            }
            $socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $error, 0.5);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(100_000);
        }

        throw new \RuntimeException('the model stand-in did not start answering: ' . $this->process->log());
    }
}
