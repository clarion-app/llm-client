<?php

namespace Tests\RealProcess\Support;

use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use Illuminate\Support\Facades\Context;

/**
 * Executes the two ledger operations inside the worker that calls them, so a
 * SIGKILL of that worker kills the effect part-way. Everything else goes
 * through the package's own executor.
 *
 * `ledger.write` appends `started <run> <call> <unix ms>` to the ledger file,
 * works for `ledger_seconds`, then appends `done <run> <call> <unix ms>`. The
 * file lives outside the database, so it shows what a rollback cannot hide.
 */
class LiveLedgerToolExecutor extends McpToolExecutor
{
    public function executeHttpCall(string $method, string $path, array $query, array $body, McpSession $session, array $extraHeaders = [], ?int $timeoutSeconds = null): array
    {
        if ($path === '/ledger/write') {
            return $this->write();
        }
        if ($path === '/ledger/read') {
            return $this->envelope(['lines' => count(file($this->ledger(), FILE_SKIP_EMPTY_LINES) ?: [])]);
        }

        return parent::executeHttpCall($method, $path, $query, $body, $session, $extraHeaders, $timeoutSeconds);
    }

    private function write(): array
    {
        $run = (string) (Context::get('run_id') ?? 'no-run');
        $call = (string) (Context::get('tool_call_id') ?? 'no-call');
        $seconds = (float) (LiveApplication::$live['ledger_seconds'] ?? 4);

        $this->append('started', $run, $call);

        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            usleep(250_000);
            // The sign of life a real transfer would give through its progress callback.
            app(ActionLiveness::class)->pulse();
        }

        $this->append('done', $run, $call);

        return $this->envelope(['written' => count(file($this->ledger(), FILE_SKIP_EMPTY_LINES) ?: [])]);
    }

    private function append(string $mark, string $run, string $call): void
    {
        file_put_contents(
            $this->ledger(),
            sprintf("%s %s %s %d\n", $mark, $run, $call, (int) round(microtime(true) * 1000)),
            FILE_APPEND | LOCK_EX,
        );
    }

    private function ledger(): string
    {
        $path = (string) LiveApplication::$live['ledger_path'];
        if (!is_file($path)) {
            touch($path);
        }

        return $path;
    }

    /** @return array{content: list<array<string, string>>, isError: bool, status: int} */
    private function envelope(array $payload): array
    {
        return [
            'content' => [['type' => 'text', 'mimeType' => 'application/json', 'text' => json_encode($payload)]],
            'isError' => false,
            'status' => 200,
        ];
    }
}
