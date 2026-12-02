<?php

namespace ClarionApp\LlmClient\Commands;

use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Services\ProgressEligibility;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The once-a-minute sweep behind task progress. A nudge from the code that
 * changes a task covers a change; this covers everything else: a first
 * message that is due, a status message due by its interval (and the sign of
 * life a long action gives), a task that ended whose status message was never
 * closed (a lost nudge), and a status row whose task no longer exists.
 *
 * It only pushes the emission job (or closes a row silently); the channel is
 * never called from here.
 *
 * Usage:
 *   php artisan llm-client:emit-run-progress
 */
class EmitRunProgressCommand extends Command
{
    private const CHUNK_SIZE = 200;

    protected $signature = 'llm-client:emit-run-progress';

    protected $description = 'Push progress updates for tasks reporting into a messaging conversation, and close the status messages of ended tasks';

    public function handle(ProgressEligibility $eligibility): int
    {
        if (!config('llm-client.progress.enabled', true)) {
            return self::SUCCESS;
        }

        $pushed = $this->sweepStatusRows();
        $pushed += $this->sweepFirstMessages($eligibility);

        $this->info("Progress updates queued: {$pushed}");

        return self::SUCCESS;
    }

    /**
     * Rows still open: closed silently when their run is gone, pushed when
     * their run has ended or been stopped (the message must be closed), and
     * pushed when due by the interval of their mode.
     */
    private function sweepStatusRows(): int
    {
        $pushed = 0;
        $now = now();
        $editInterval = (int) config('llm-client.progress.edit_interval_seconds', 60);
        $appendInterval = (int) config('llm-client.progress.append_interval_seconds', 900);

        DB::table('agent_run_status_messages')
            ->whereNull('finalized_at')
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ($rows) use (&$pushed, $now, $editInterval, $appendInterval) {
                $runs = AgentRun::whereIn('id', $rows->pluck('run_id')->all())->get()->keyBy('id');

                foreach ($rows as $row) {
                    $run = $runs->get($row->run_id);

                    if ($run === null) {
                        DB::table('agent_run_status_messages')
                            ->where('id', $row->id)
                            ->whereNull('finalized_at')
                            ->update(['finalized_at' => $now->format('Y-m-d H:i:s.u'), 'claim_token' => null, 'claimed_until' => null, 'updated_at' => $now->format('Y-m-d H:i:s.u')]);

                        continue;
                    }

                    $over = $run->end_state !== RunEndState::InProgress || $run->cancelled_at !== null;
                    $interval = $row->mode === 'append' ? $appendInterval : $editInterval;
                    $due = $row->message_ref === null && (int) $row->messages_sent === 0
                        || $row->last_emitted_at === null
                        || ((float) $now->format('U.u') - (float) \Illuminate\Support\Carbon::parse($row->last_emitted_at)->format('U.u')) >= $interval;

                    if ($over || $due) {
                        $pushed += $this->push((string) $row->run_id);
                    }
                }
            }, 'id');

        return $pushed;
    }

    /** In-progress root runs in a messaging conversation, past the quiet period, with no status row yet. */
    private function sweepFirstMessages(ProgressEligibility $eligibility): int
    {
        $pushed = 0;
        $cutoff = now()->subSeconds((int) config('llm-client.progress.quiet_period_seconds', 60))->format('Y-m-d H:i:s.u');

        DB::table('agent_runs')
            ->join('conversations', 'conversations.id', '=', 'agent_runs.conversation_id')
            ->where('agent_runs.end_state', RunEndState::InProgress->value)
            ->whereNull('agent_runs.cancelled_at')
            ->where('agent_runs.started_at', '<=', $cutoff)
            ->where('conversations.channel', '<>', 'web')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('agent_run_status_messages')
                    ->whereColumn('agent_run_status_messages.run_id', 'agent_runs.id');
            })
            ->orderBy('agent_runs.id')
            ->select('agent_runs.id')
            ->chunkById(self::CHUNK_SIZE, function ($candidates) use (&$pushed, $eligibility) {
                foreach (AgentRun::whereIn('id', $candidates->pluck('id')->all())->get() as $run) {
                    if ($eligibility->conversationFor($run) !== null) {
                        $pushed += $this->push((string) $run->id);
                    }
                }
            }, 'agent_runs.id', 'id');

        return $pushed;
    }

    private function push(string $runId): int
    {
        try {
            // Straight to the queue, past the job's uniqueness lock: a lock
            // left by a nudge whose job was lost must not keep the sweep from
            // repairing it. The claim on the status row keeps duplicates safe.
            app(Dispatcher::class)->dispatch(new EmitRunProgressJob($runId));

            return 1;
        } catch (\Throwable $e) {
            Log::warning('llm-client:emit-run-progress: a progress update could not be queued', [
                'run_id' => $runId,
                'error' => \ClarionApp\LlmClient\Support\RecordableReason::of($e->getMessage()),
            ]);

            return 0;
        }
    }
}
