<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\AgentRun;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;

/**
 * Asks for a progress update for a run: pushes the emission job when the run
 * reports into a messaging conversation, and does nothing otherwise.
 *
 * It sits on the checkpoint hot path, so it never throws, answers from a
 * bounded per-process memo of which runs are eligible, and puts all of the
 * real work (the progress view, the channel call) on a queue.
 */
class RunProgressNudge
{
    private const MAX_REMEMBERED_RUNS = 512;

    /** @var array<string, bool> run id => whether it reports progress */
    private array $eligible = [];

    public function nudge(string $runId): void
    {
        try {
            if (!config('llm-client.progress.enabled', true)) {
                return;
            }

            if (!$this->isEligible($runId)) {
                return;
            }

            // A synchronous queue would run the channel call right here, on
            // the worker doing the task: the one thing progress must never
            // do. Such an installation is served by the once-a-minute sweep.
            $job = new EmitRunProgressJob($runId, true);
            if ($this->runsInline($job)) {
                return;
            }

            dispatch($job)->afterCommit();
        } catch (\Throwable $e) {
            // A queue that is down, a database that fails: the once-a-minute
            // sweep repairs what this drops.
            try {
                Log::debug('RunProgressNudge: progress update not queued: '.\ClarionApp\LlmClient\Support\RecordableReason::of($e->getMessage()));
            } catch (\Throwable) {
                // Logging must not be able to fail the work either.
            }
        }
    }

    /**
     * Whether pushing the job would run it in this process, inside the call
     * that asked. A recording queue double hands the jobs it was not told to
     * record on to the real connection, so it is asked too.
     */
    private function runsInline(EmitRunProgressJob $job): bool
    {
        $connection = Queue::connection();

        if ($connection instanceof SyncQueue) {
            return true;
        }

        if ($connection instanceof QueueFake) {
            return !$connection->shouldFakeJob($job)
                && config('queue.connections.'.config('queue.default').'.driver') === 'sync';
        }

        return false;
    }

    private function isEligible(string $runId): bool
    {
        if (array_key_exists($runId, $this->eligible)) {
            return $this->eligible[$runId];
        }

        $run = AgentRun::find($runId);
        $answer = $run !== null && app(ProgressEligibility::class)->conversationFor($run) !== null;

        if (count($this->eligible) >= self::MAX_REMEMBERED_RUNS) {
            // Keep the newest half; the memo only saves queries.
            $this->eligible = array_slice($this->eligible, intdiv(self::MAX_REMEMBERED_RUNS, 2), null, true);
        }

        return $this->eligible[$runId] = $answer;
    }
}
