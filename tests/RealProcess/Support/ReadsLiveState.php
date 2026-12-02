<?php

namespace Tests\RealProcess\Support;

use Illuminate\Support\Facades\DB;

/**
 * Read-only helpers for situations: what the live processes left in the
 * database and the ledger, and a poll of the real progress endpoint.
 * Nothing here changes state.
 */
trait ReadsLiveState
{
    /** The newest root run of a conversation, or null. */
    protected function rootRun(string $conversationId): ?object
    {
        return DB::table('agent_runs')
            ->where('conversation_id', $conversationId)
            ->orderByDesc('started_at')
            ->first() ?: null;
    }

    protected function waitForRun(string $conversationId, float $seconds = 60): object
    {
        $found = null;
        $this->live->waitUntil(function () use ($conversationId, &$found) {
            $found = $this->rootRun($conversationId);

            return $found !== null;
        }, $seconds, "a run exists for conversation {$conversationId}");

        return $found;
    }

    /** @return list<object> messages of a conversation, oldest first */
    protected function messagesOf(string $conversationId): array
    {
        return DB::table('messages')
            ->where('conversation_id', $conversationId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** Assistant messages the user reads as the agent's replies (not notices). @return list<object> */
    protected function agentReplies(string $conversationId): array
    {
        return array_values(array_filter($this->messagesOf($conversationId), fn ($m) => $m->role === 'assistant' && !$this->isNotice($m)));
    }

    /** Notices posted by the task (resume, report, question expiry...). @return list<object> */
    protected function notices(string $conversationId, ?string $notice = null): array
    {
        return array_values(array_filter($this->messagesOf($conversationId), function ($m) use ($notice) {
            if (!$this->isNotice($m)) {
                return false;
            }
            $data = json_decode((string) $m->tool_data, true);

            return $notice === null || ($data['notice'] ?? null) === $notice;
        }));
    }

    protected function isNotice(object $message): bool
    {
        $data = json_decode((string) ($message->tool_data ?? ''), true);

        return is_array($data) && ($data['kind'] ?? null) === 'task_resume_notice';
    }

    /** Unix seconds of a database timestamp written by the live processes (UTC). */
    protected function unix(?string $timestamp): ?float
    {
        if ($timestamp === null) {
            return null;
        }

        return (float) \Illuminate\Support\Carbon::parse($timestamp, 'UTC')->format('U.u');
    }

    /**
     * Poll the real progress endpoint every 100 ms until `$stop(timeline)` or the deadline.
     *
     * @param callable(list<array{t: float, state: string, resume_count: int}>): bool $stop
     * @return list<array{t: float, state: string, resume_count: int}> one entry per state change
     */
    protected function watchProgress(LiveClient $client, string $runId, callable $stop, float $seconds, ?callable $each = null): array
    {
        $timeline = [];
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $response = $client->progress($runId);
            if ($response->getStatusCode() === 200) {
                $body = LiveClient::json($response);
                $state = (string) ($body['state'] ?? '');
                $last = $timeline === [] ? null : $timeline[array_key_last($timeline)];
                if ($last === null || $last['state'] !== $state) {
                    $timeline[] = ['t' => microtime(true), 'state' => $state, 'resume_count' => (int) ($body['resume_count'] ?? 0)];
                }
            }
            if ($each !== null) {
                $each($timeline);
            }
            if ($stop($timeline)) {
                return $timeline;
            }
            usleep(10_000);
        }

        return $timeline;
    }

    /** @param list<array{t: float, state: string}> $timeline @return list<string> */
    protected function states(array $timeline): array
    {
        return array_column($timeline, 'state');
    }

    /** @param list<array{t: float, state: string}> $timeline */
    protected function firstSeen(array $timeline, string $state, float $after = 0.0): ?float
    {
        foreach ($timeline as $entry) {
            if ($entry['state'] === $state && $entry['t'] >= $after) {
                return $entry['t'];
            }
        }

        return null;
    }

    /**
     * Ledger lines per call id: how many `started` and `done`.
     *
     * @return array<string, array{started: int, done: int}>
     */
    protected function ledgerByCall(): array
    {
        $calls = [];
        foreach ($this->live->ledger() as $line) {
            $calls[$line['call']] ??= ['started' => 0, 'done' => 0];
            $calls[$line['call']][$line['mark']]++;
        }

        return $calls;
    }
}
