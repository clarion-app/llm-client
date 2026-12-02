<?php

namespace ClarionApp\LlmClient\Jobs;

use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Services\RunProgressEmitter;
use ClarionApp\LlmClient\Support\RecordableReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Shows a task's progress on its messaging channel: one emission, on a queue
 * worker, so the channel call never runs on the worker doing the task and
 * nothing it does can reach the task.
 *
 * The worker's alarm at `$timeout` kills the process without running any
 * handler, which leaves the emission claim held until it expires. So one
 * emission makes at most three channel calls (three times the channel's own
 * ten-second limit is under the 45 s here), and the claim (60 s) outlasts the
 * job. Uniqueness only cuts queue churn: the claim on the status row is what
 * keeps two workers from both talking to the channel.
 */
class EmitRunProgressJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 45;

    public int $tries = 1;

    public int $uniqueFor = 30;

    public function __construct(public readonly string $runId, public readonly bool $nudged = false)
    {
        $queue = config('llm-client.progress.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function uniqueId(): string
    {
        return $this->runId;
    }

    public function handle(RunProgressEmitter $emitter): void
    {
        // On a synchronous queue a nudge would run the channel call inside
        // the call that made the change, on the worker doing the task: the one
        // thing progress must never do. The sweep (its own process) is what
        // serves such an installation.
        if ($this->nudged && $this->job instanceof SyncJob) {
            return;
        }

        try {
            $emitter->emit($this->runId);
        } catch (\Throwable $e) {
            $reason = RecordableReason::of(get_class($e).': '.$e->getMessage());

            try {
                DB::table('agent_run_status_messages')
                    ->where('run_id', $this->runId)
                    ->update([
                        'failures' => DB::raw('failures + 1'),
                        'last_failure_reason' => AgentRunStatusMessage::cut($reason, AgentRunStatusMessage::FAILURE_REASON_MAX),
                        'last_failure_at' => now()->format('Y-m-d H:i:s.u'),
                    ]);
            } catch (\Throwable) {
                // Recording the failure must not be able to fail the job either.
            }

            try {
                Log::warning('EmitRunProgressJob: a progress update failed', ['run_id' => $this->runId, 'reason' => $reason]);
            } catch (\Throwable) {
            }
        }
    }
}
