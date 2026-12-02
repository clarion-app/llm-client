<?php

namespace Tests\RealProcess\Support;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

/**
 * Control class of the Telegram Bot API stand-in (`bin/stand-in-telegram.php`).
 * It never writes a bot token: the call log replaces the token in the path.
 */
final class StandInTelegram
{
    private LiveProcess $process;
    private string $dir;
    private int $port;
    private ?string $webhookUrl = null;

    public function __construct(string $scratchDir)
    {
        $this->dir = $scratchDir . '/telegram';
        @mkdir($this->dir, 0700, true);
    }

    public function start(): self
    {
        $this->port = StandInModel::freePort();
        foreach (['calls.jsonl', 'updates.json', 'counter', 'fail.json'] as $file) {
            file_put_contents($this->dir . '/' . $file, '');
        }

        $this->process = new LiveProcess(
            'stand-in:telegram',
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/bin/stand-in-telegram.php'],
            $this->dir . '/server.log',
            ['PHP_CLI_SERVER_WORKERS' => '4', 'STAND_IN_TELEGRAM_DIR' => $this->dir],
        );
        $this->process->start();

        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $error, 0.5);
            if ($socket !== false) {
                fclose($socket);

                return $this;
            }
            usleep(100_000);
        }

        throw new \RuntimeException('the Telegram stand-in did not start: ' . $this->process->log());
    }

    public function stop(): void
    {
        if (isset($this->process)) {
            $this->process->kill();
        }
    }

    /** Base URL the package's client appends `/bot<token>/` to. */
    public function baseUrl(): string
    {
        return "http://127.0.0.1:{$this->port}";
    }

    public function logPath(): string
    {
        return $this->dir . '/calls.jsonl';
    }

    public function serverLogPath(): string
    {
        return $this->dir . '/server.log';
    }

    public function process(): ?LiveProcess
    {
        return $this->process ?? null;
    }

    /** The live web front's webhook route, which webhookUpdate() posts to. */
    public function sendWebhooksTo(string $url): void
    {
        $this->webhookUrl = $url;
    }

    /** @return list<array{at: float, method: string, params: array<string, mixed>}> */
    public function calls(?string $method = null): array
    {
        $rows = [];
        foreach (file($this->logPath(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && ($method === null || $row['method'] === $method)) {
                $rows[] = ['at' => $row['at'], 'method' => $row['method'], 'params' => $row['params'] ?? []];
            }
        }

        return $rows;
    }

    /** @return list<string> text of every sendMessage to the chat, in order */
    public function messagesTo(int $chatId): array
    {
        $texts = [];
        foreach ($this->calls('sendMessage') as $call) {
            if ((int) ($call['params']['chat_id'] ?? 0) === $chatId) {
                $texts[] = (string) ($call['params']['text'] ?? '');
            }
        }

        return $texts;
    }

    /** Queue an update for getUpdates (polling mode). */
    public function pushUpdate(array $update): void
    {
        $path = $this->dir . '/updates.json';
        $handle = fopen($path, 'c+');
        flock($handle, LOCK_EX);
        $all = json_decode((string) stream_get_contents($handle), true) ?: [];
        $update['update_id'] ??= count($all) + 1000;
        $all[] = $update;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($all));
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** Post an update to the live web front's real webhook route (webhook mode). */
    public function webhookUpdate(array $update, string $secret): ResponseInterface
    {
        if ($this->webhookUrl === null) {
            throw new \LogicException('sendWebhooksTo() has not been called');
        }
        $update['update_id'] ??= random_int(1000, 999999);

        return (new Client(['http_errors' => false, 'timeout' => 60]))->post($this->webhookUrl, [
            'headers' => ['X-Telegram-Bot-Api-Secret-Token' => $secret],
            'json' => $update,
        ]);
    }

    /** The next call to `$method` fails with the given code and description. */
    public function failNext(string $method, int $code, string $description): void
    {
        $path = $this->dir . '/fail.json';
        $queued = json_decode((string) file_get_contents($path), true) ?: [];
        $queued[] = ['method' => $method, 'code' => $code, 'description' => $description];
        file_put_contents($path, json_encode($queued));
    }
}
