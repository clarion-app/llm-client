<?php

namespace Tests\Fixtures\OneShotStandIn;

/**
 * Control class of a stand-in model server: `php -S` on a free local port,
 * answering `POST /v1/chat/completions` (OpenAI, llama.cpp) and
 * `POST /v1/messages` (Anthropic) from a scenario this class writes.
 *
 * Scenario keys (all optional):
 *  - `answer`: `text` (default), `status`, `empty_content`,
 *    `whitespace_content`, `no_choices`, `tool_calls_only`, `not_json`,
 *    `redirect`;
 *  - `text`, `usage` (`full` default, `input`, `output`, `none`),
 *    `input_tokens` (120), `output_tokens` (30), `model` (the model name
 *    reported back; the requested one by default) for `text`;
 *  - `status` (HTTP code, for `status` and `redirect`), `pad` (characters
 *    added to the echoing error body), `location` (for `redirect`);
 *  - `sleep`: seconds to wait before answering, after the request is logged.
 *
 * Any method other than POST is answered 405 and logged.
 */
final class OneShotStandIn
{
    /** @var resource|null */
    private $process = null;

    private ?int $pid = null;

    private int $port = 0;

    private string $dir;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir().'/oneshot-standin-'.bin2hex(random_bytes(6));
    }

    /** A local port with nothing listening on it (at the moment of asking). */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException("no free port: {$error}");
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    public function start(array $scenario = []): self
    {
        if ($this->process !== null) {
            return $this;
        }

        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        file_put_contents($this->logPath(), '');
        $this->scenario($scenario);

        $env = getenv();
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $env['ONESHOT_STANDIN_DIR'] = $this->dir;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->port = self::freePort();
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:'.$this->port, __DIR__.'/router.php'],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', $this->dir.'/server.out', 'a'],
                    2 => ['file', $this->dir.'/server.out', 'a'],
                ],
                $pipes,
                $this->dir,
                $env,
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('the stand-in model server could not be started');
            }
            $this->process = $process;
            $this->pid = (int) proc_get_status($process)['pid'];

            if ($this->waitUntilAnswering(10.0)) {
                $stand = $this;
                register_shutdown_function(static function () use ($stand): void {
                    $stand->stop();
                });

                return $this;
            }

            // The port was taken between asking and binding: try another.
            $this->kill();
        }

        throw new \RuntimeException('the stand-in model server did not start: '.@file_get_contents($this->dir.'/server.out'));
    }

    /** The server address, without any path: `http://127.0.0.1:{port}`. */
    public function url(): string
    {
        return 'http://127.0.0.1:'.$this->port;
    }

    public function port(): int
    {
        return $this->port;
    }

    /** The process id of the `php -S` server, or null when it is not running. */
    public function pid(): ?int
    {
        return $this->pid;
    }

    /** Replace the scenario; it applies from the next request on. */
    public function scenario(array $scenario): self
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        file_put_contents($this->dir.'/scenario.json', json_encode((object) $scenario, JSON_THROW_ON_ERROR));

        return $this;
    }

    /**
     * Every request received so far, oldest first. Each row: at, method,
     * path, model, has_tools, stream_present, stream, messages, system,
     * authorization, x_api_key, host, body_length.
     *
     * @return list<array<string, mixed>>
     */
    public function requests(): array
    {
        if (!is_file($this->logPath())) {
            return [];
        }
        $rows = [];
        foreach (file($this->logPath(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** Stop the server and remove its working files. Safe to call twice. */
    public function stop(): void
    {
        $this->kill();

        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    private function logPath(): string
    {
        return $this->dir.'/requests.jsonl';
    }

    private function kill(): void
    {
        if ($this->process === null) {
            return;
        }

        $process = $this->process;
        $pid = $this->pid;
        $this->process = null;
        $this->pid = null;

        if (proc_get_status($process)['running']) {
            proc_terminate($process, 15);
            $deadline = microtime(true) + 3.0;
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(20000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
                $deadline = microtime(true) + 2.0;
                while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                    usleep(20000);
                }
            }
        }
        proc_close($process);

        // proc_close() has reaped the child; wait for its socket to close too.
        if ($pid !== null) {
            $deadline = microtime(true) + 2.0;
            while (is_dir('/proc/'.$pid) && microtime(true) < $deadline) {
                usleep(20000);
            }
        }
    }

    private function waitUntilAnswering(float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($this->process === null || !proc_get_status($this->process)['running']) {
                return false;
            }
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return true;
            }
            usleep(50000);
        }

        return false;
    }
}
