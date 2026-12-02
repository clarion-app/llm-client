<?php

namespace ClarionApp\LlmClient\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The sign of life a running action leaves on its run.
 *
 * `beat()` is the only writer of `agent_runs.last_alive_at`. It is not a
 * checkpoint: it writes no other column, opens no step, claims no budget,
 * announces nothing and does not touch the lease expiry. Only the worker that
 * holds the run's lease stamps it, at most once per configured interval per
 * run, and nothing it does can fail the work it reports on.
 *
 * The runs currently inside an action live on a process-static stack, not in
 * `Context`, because Context is carried into every job the process dispatches.
 * A nested `during()` (an in-process helper) stacks its run on its parent's, so
 * one pulse stamps both.
 */
class ActionLiveness
{
    private const MAX_REMEMBERED_RUNS = 500;

    /** @var list<string> */
    private static array $stack = [];

    /** @var array<string, float> run id => unix time (seconds, fractional) of the last write */
    private array $lastWrite = [];

    /**
     * Run $body with $runId on the stack; the run leaves the stack however
     * $body exits.
     */
    public function during(string $runId, Closure $body): mixed
    {
        self::$stack[] = $runId;

        try {
            return $body();
        } finally {
            array_pop(self::$stack);
        }
    }

    /**
     * Request options that make a Guzzle/curl transfer report progress.
     * Empty when no run is inside an action, so no callback is attached.
     *
     * @return array<string, mixed>
     */
    public function httpOptions(): array
    {
        if (self::$stack === []) {
            return [];
        }

        return ['progress' => function (...$args): void {
            $this->pulse();
        }];
    }

    /** Beat every run on the stack. Never throws. */
    public function pulse(): void
    {
        try {
            foreach (array_unique(self::$stack) as $runId) {
                $this->beat($runId);
            }
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }
    }

    /** Stamp the run's `last_alive_at`, throttled. Never throws. */
    public function beat(string $runId): void
    {
        try {
            // A write inside a caller's transaction would be rolled back with it
            // or hold its locks; skip without using up the interval.
            if (DB::transactionLevel() > 0) {
                return;
            }

            $now = now();
            $nowSeconds = (float) $now->format('U.u');
            $interval = max(0, (int) config('llm-client.progress.liveness_interval_seconds', 30));

            $last = $this->lastWrite[$runId] ?? null;
            if ($last !== null && ($nowSeconds - $last) < $interval) {
                return;
            }

            $this->remember($runId, $nowSeconds, $interval);

            $affected = DB::table('agent_runs')
                ->where('id', $runId)
                ->where('lease_holder', app(RunLease::class)->nonce())
                ->where('end_state', 'in_progress')
                ->update(['last_alive_at' => $now->format('Y-m-d H:i:s.u')]);

            if ($affected > 0) {
                // A sign of life is news for the status message: ask for an
                // update, in its own try/catch.
                try {
                    app(RunProgressNudge::class)->nudge($runId);
                } catch (\Throwable $e) {
                    $this->logFailure($e);
                }
            }
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }
    }

    private function remember(string $runId, float $nowSeconds, int $interval): void
    {
        $this->lastWrite[$runId] = $nowSeconds;

        if (count($this->lastWrite) <= self::MAX_REMEMBERED_RUNS) {
            return;
        }

        // Entries older than the interval no longer throttle anything.
        $this->lastWrite = array_filter(
            $this->lastWrite,
            static fn (float $at) => ($nowSeconds - $at) < $interval,
        );

        // Still too many runs inside one interval: keep the newest half.
        if (count($this->lastWrite) > self::MAX_REMEMBERED_RUNS) {
            $this->lastWrite = array_slice($this->lastWrite, intdiv(self::MAX_REMEMBERED_RUNS, 2), null, true);
        }
    }

    private function logFailure(\Throwable $e): void
    {
        try {
            Log::debug('ActionLiveness: sign of life not written: '.$e->getMessage());
        } catch (\Throwable) {
            // Logging must not be able to fail the work either.
        }
    }
}
