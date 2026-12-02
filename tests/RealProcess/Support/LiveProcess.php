<?php

namespace Tests\RealProcess\Support;

/**
 * One named child process in its own process group, with stdout and stderr
 * appended to a log file.
 *
 * The group is made with setsid(1) so that a signal sent to the group reaches
 * every descendant (a queue worker's children, a scheduler tick's commands).
 */
final class LiveProcess
{
    /** @var resource|null */
    private $handle = null;
    private int $pid = 0;
    /** @var list<string> */
    private array $command;

    /** @param list<string> $command */
    public function __construct(
        public readonly string $name,
        array $command,
        public readonly string $logPath,
        private readonly array $env = [],
        private readonly ?string $cwd = null,
    ) {
        $this->command = $command;
    }

    public function start(): void
    {
        if ($this->isRunning()) {
            return;
        }

        $setsid = self::setsidBinary();
        if ($setsid === null) {
            throw new \RuntimeException('setsid is not available, so processes cannot get their own process group');
        }

        file_put_contents($this->logPath, sprintf("--- %s started %s ---\n", $this->name, gmdate('c')), FILE_APPEND);

        $this->handle = proc_open(
            array_merge([$setsid], $this->command),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->logPath, 'a'], 2 => ['file', $this->logPath, 'a']],
            $pipes,
            $this->cwd,
            array_merge(getenv(), $this->env),
        );

        if (!is_resource($this->handle)) {
            throw new \RuntimeException("could not start {$this->name}");
        }

        $status = proc_get_status($this->handle);
        $this->pid = (int) $status['pid'];
    }

    public function pid(): int
    {
        return $this->pid;
    }

    /** The process group id: the process is its own group leader. */
    public function pgid(): int
    {
        return $this->pid;
    }

    public function isRunning(): bool
    {
        if ($this->handle === null) {
            return false;
        }

        $status = proc_get_status($this->handle);
        if (!$status['running']) {
            $this->reap();

            return false;
        }

        return true;
    }

    /** Signal the whole group, then wait until the leader has been reaped. */
    public function kill(int $signal = SIGKILL, float $waitSeconds = 10.0): void
    {
        if ($this->pid > 0) {
            @posix_kill(-$this->pid, $signal);
        }

        $deadline = microtime(true) + $waitSeconds;
        while ($this->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
        }
    }

    /** True while any process remains in the group. */
    public function groupAlive(): bool
    {
        if ($this->pid <= 0) {
            return false;
        }
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
            $content = @file_get_contents($stat);
            if ($content !== false && preg_match('/^\d+ \(.*\) (\w) (-?\d+) (-?\d+) /s', $content, $m)
                && (int) $m[3] === $this->pid && $m[1] !== 'Z') {
                return true;
            }
        }

        return false;
    }

    public function log(): string
    {
        return is_file($this->logPath) ? (string) file_get_contents($this->logPath) : '';
    }

    private function reap(): void
    {
        if ($this->handle !== null) {
            @proc_close($this->handle);
            $this->handle = null;
        }
    }

    private static function setsidBinary(): ?string
    {
        foreach (['/usr/bin/setsid', '/bin/setsid', '/usr/local/bin/setsid'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
