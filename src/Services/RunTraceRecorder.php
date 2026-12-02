<?php

namespace ClarionApp\LlmClient\Services;

use Carbon\CarbonInterface;
use ClarionApp\LlmClient\Events\RunActionUpdated;
use ClarionApp\LlmClient\Events\RunStepUpdated;
use ClarionApp\LlmClient\Events\RunUpdated;
use ClarionApp\LlmClient\Models\CostReservation;
use ClarionApp\LlmClient\ValueObjects\ActionOutcome;
use ClarionApp\LlmClient\ValueObjects\ActionType;
use ClarionApp\LlmClient\ValueObjects\BudgetWorkKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use ClarionApp\LlmClient\ValueObjects\RunRelation;
use ClarionApp\LlmClient\ValueObjects\TraceExportConfig;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RunTraceRecorder
{
    /**
     * Wall-clock format for started_at/ended_at. Sub-second precision, because
     * duration_ms is derived from the two endpoints (data-model.md §3) and a
     * second-precision endpoint would make the derived figure meaningless.
     *
     * Microseconds rather than milliseconds: the endpoints are truncated on the
     * way in, so a millisecond column would inflate each step's derived duration
     * by up to 1 ms, and a run's steps could then out-total the run itself —
     * tripping the C6 clamp on rounding noise rather than on real disagreement.
     */
    private const TIMESTAMP_FORMAT = 'Y-m-d H:i:s.u';

    private ContentSanitizer $sanitizer;

    public function __construct(?ContentSanitizer $sanitizer = null)
    {
        $this->sanitizer = $sanitizer ?? app(ContentSanitizer::class);
    }

    /**
     * Fire a Phase 6 (US3) live-update event, isolated in its own try/catch
     * so a broadcast failure (e.g. Pusher unreachable, or — as
     * RunTraceRecorderBroadcastTest proves — a listener that throws) can
     * never undo or mask the recording write it's reporting on, nor change
     * the calling method's return value (standing rule 7). A narrower inner
     * try/catch immediately around the event() call, rather than relying on
     * the surrounding method's own try/catch, per research.md D3's
     * documented alternative — the surrounding catch exists to log a failed
     * *write*, and reusing it here would misreport a broadcast failure as a
     * write failure and, for openStep()/openAction(), would turn an
     * already-successful insert's id into a null return value.
     */
    private function broadcast(\Closure $emit): void
    {
        try {
            $emit();
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: broadcast failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Cut an end_reason to the 256 characters its varchar(256) column holds,
     * multibyte-safe (research F7). Null stays null: a state that carries no
     * reason must not gain one.
     */
    private static function cutReason(?string $reason): ?string
    {
        return $reason === null ? null : mb_substr($reason, 0, 256);
    }

    /**
     * Enqueue this run for external forwarding (Phase 4, US2), in its own
     * inner try/catch mirroring broadcast()'s isolation pattern immediately
     * above: a failure here must never undo or mask the caller's own write,
     * nor change the caller's return value (void here, but the same standing
     * rule as broadcast()). A single local write only -- no network I/O, no
     * payload assembly on this path; that happens later, on the scheduler
     * tick, in ForwardRunTracesCommand.
     *
     * Immediately after the insert, trims the buffer back down to
     * export.buffer_max_records if it overflowed (Phase 5, US3, FR-018) --
     * on the same request that produced the overflow, oldest rows first.
     *
     * Public (not just closeRun()'s private helper): ResolveAbandonedRunsCommand
     * calls this directly, once per swept run id, after its own bulk
     * DB::table('agent_runs')->update(...) closes the run without going
     * through closeRun() -- the sweep's bulk-update shape (one grouped
     * eligibility query, then per-run terminal UPDATEs without closeRun()'s
     * extra re-transition/reason/step-duration bookkeeping) predates
     * forwarding and is deliberately preserved here rather than rerouted
     * through closeRun(), so this method is the seam that gives an abandoned
     * run the same "forwarded, not omitted" guarantee closeRun() gives every
     * other terminal state (spec.md US2 Acceptance Scenario 2) without
     * disturbing that shape.
     */
    public function enqueueForwarding(string $runId): void
    {
        try {
            $config = TraceExportConfig::resolve();

            if (!in_array('external', $config->destinations, true)) {
                return;
            }

            DB::table('agent_run_export_queue')->insert([
                'id' => (string) Str::uuid(),
                'run_id' => $runId,
                'attempts' => 0,
                'next_attempt_at' => null,
                'created_at' => now()->format('Y-m-d H:i:s'),
            ]);

            $this->trimExportQueueOverflow($config->bufferMaxRecords);
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: enqueueForwarding failed', [
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Delete the oldest rows in agent_run_export_queue, by created_at, down
     * to $bufferMaxRecords -- never the newest (FR-018). The evicted count
     * is recorded via BufferEvictionCounter's cross-process atomic counter
     * (the same add-then-increment primitive this codebase already uses for
     * budget/overflow bookkeeping -- see life-log-backend's RequestBudget)
     * so ForwardRunTracesCommand can fold it into its next aggregate log
     * line, even though the eviction itself happens here, on a request
     * process, not on the scheduler tick.
     *
     * SQLite (the test suite's driver) has no DELETE ... ORDER BY ... LIMIT,
     * so the oldest ids are selected first and then deleted by id -- this
     * also works unchanged on MySQL/MariaDB in deployment.
     */
    private function trimExportQueueOverflow(int $bufferMaxRecords): void
    {
        $overflow = DB::table('agent_run_export_queue')->count() - $bufferMaxRecords;

        if ($overflow <= 0) {
            return;
        }

        $oldestIds = DB::table('agent_run_export_queue')
            ->orderBy('created_at')
            ->limit($overflow)
            ->pluck('id');

        if ($oldestIds->isEmpty()) {
            return;
        }

        DB::table('agent_run_export_queue')->whereIn('id', $oldestIds)->delete();

        BufferEvictionCounter::increment($oldestIds->count());
    }

    /**
     * Open a new run record.
     *
     * @return string|null The new run id, or null if tracing is off or the write failed.
     */
    public function openRun(
        RunKind $kind,
        string $userId,
        ?string $conversationId = null,
        ?string $source = null,
        bool $streamed = false,
        ?string $model = null,
        ?string $agentId = null,
    ): ?string {
        if (!$this->enabled()) {
            return null;
        }

        try {
            $runId = (string) Str::uuid();
            $now = now()->format(self::TIMESTAMP_FORMAT);

            DB::table('agent_runs')->insert([
                'id' => $runId,
                'kind' => $kind->value,
                'user_id' => $userId,
                'conversation_id' => $conversationId,
                'source' => $source,
                'end_state' => RunEndState::InProgress->value,
                'end_reason' => null,
                'started_at' => $now,
                'ended_at' => null,
                'duration_ms' => null,
                'step_count' => 0,
                'created_at' => $now,
                'is_streamed' => $streamed,
                'model' => $model,
                'agent_id' => $agentId,
            ]);

            // Attach this run to whatever reservation admit() just placed
            // for this same admission, so closeRun()'s own fallback release
            // (below) can find it later by run_id even from a different
            // process. Resolved lazily via app() to avoid a circular
            // binding between the two classes -- BudgetGate itself depends
            // on this class for recordRefusedRun(). Best-effort: linkRun()
            // never throws, so a failure here can never stop the run from
            // opening.
            app(BudgetGate::class)->linkRun($userId, $runId);

            // Same best-effort, never-throws shape as BudgetGate::linkRun()
            // above — links this run to whatever DegradationGate::evaluate()
            // decided a few lines earlier in this same request/job
            // (085-graceful-degradation, research.md D3), so a later
            // re-entry into the same response can read the frozen decision
            // back via DegradationGate::forRun() rather than re-evaluating
            // standing that may have moved on. DegradationGate::linkRun()
            // takes a non-nullable $conversationId (unlike this method's own
            // $conversationId, nullable for the system-initiated call sites
            // that pass none) — skipped entirely when this run has no
            // conversation, since evaluate() is never reached for those
            // either (DegradationGate::evaluate() is only ever called from
            // AgentLoopService::admitInteractiveWork(), which always has one).
            if ($conversationId !== null) {
                app(\ClarionApp\LlmClient\Services\DegradationGate::class)->linkRun($userId, $conversationId, $runId);
            }

            Context::add('run_id', $runId);

            return $runId;
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to open run', [
                'user_id' => $userId,
                'conversation_id' => $conversationId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Record the elapsed time from a run's start to the moment its first
     * visible content reached the user (074-latency-metrics FR-002).
     *
     * Idempotent: the WHERE first_output_ms IS NULL guard means only the
     * first call across a run's lifetime has any effect. Called from the
     * streaming path only -- a whole (non-streamed) response never calls
     * this, so its first_output_ms stays null by construction (SC-005).
     *
     * Null run id and disabled tracing are both no-ops.
     */
    public function recordFirstOutput(?string $runId): void
    {
        if ($runId === null || !$this->enabled()) {
            return;
        }

        try {
            $startedAt = DB::table('agent_runs')
                ->where('id', $runId)
                ->value('started_at');

            if ($startedAt === null) {
                return;
            }

            $elapsedMs = $this->elapsedMs($startedAt, now(), ['run_id' => $runId]);

            DB::table('agent_runs')
                ->where('id', $runId)
                ->whereNull('first_output_ms')
                ->update(['first_output_ms' => $elapsedMs]);
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to record first output', [
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Open a new step within a run.
     *
     * @return string|null The new step id. Null run id is accepted and returns null.
     */
    public function openStep(
        ?string $runId,
        ?int $position = null,
        ?string $attemptGroupId = null,
    ): ?string {
        if ($runId === null || !$this->enabled()) {
            return null;
        }

        try {
            $stepId = (string) Str::uuid();
            $now = now()->format(self::TIMESTAMP_FORMAT);

            // Derive position from 1 + COUNT(*) if not provided (contract C11)
            if ($position === null) {
                $count = (int) DB::table('agent_run_steps')
                    ->where('run_id', $runId)
                    ->count();
                $position = $count + 1;
            }

            DB::table('agent_run_steps')->insert([
                'id' => $stepId,
                'run_id' => $runId,
                'position' => $position,
                'attempt_group_id' => $attemptGroupId,
                'end_state' => RunEndState::InProgress->value,
                'end_reason' => null,
                'started_at' => $now,
                'ended_at' => null,
                'duration_ms' => null,
                'wait_ms' => null,
                'attempt_count' => 1,
            ]);

            $this->broadcast(fn () => event(new RunStepUpdated($stepId)));

            return $stepId;
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to open step', [
                'run_id' => $runId,
                'position' => $position,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Increment a still-open step's attempt count without closing it.
     * Called on a retry that re-enters the loop, so a retried round stays one step (FR-011).
     * No-op on a terminal step (contract C12).
     */
    public function recordStepAttempt(?string $stepId): void
    {
        if ($stepId === null || !$this->enabled()) {
            return;
        }

        try {
            $current = DB::table('agent_run_steps')
                ->where('id', $stepId)
                ->value('end_state');

            // No-op on terminal steps (contract C12)
            if ($current !== null && $current !== RunEndState::InProgress->value) {
                Log::warning('RunTraceRecorder: recordStepAttempt on terminal step', [
                    'step_id' => $stepId,
                    'current_state' => $current,
                ]);
                return;
            }

            DB::table('agent_run_steps')
                ->where('id', $stepId)
                ->where('end_state', RunEndState::InProgress->value)
                ->increment('attempt_count');
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to record step attempt', [
                'step_id' => $stepId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Close a step with an end state.
     * attempt_count is preserved from recordStepAttempt calls; closeStep does not modify it.
     */
    public function closeStep(
        ?string $stepId,
        RunEndState $endState,
        ?string $reason = null,
        ?int $waitMs = null,
    ): void {
        if ($stepId === null || !$this->enabled()) {
            return;
        }

        try {
            // Check for re-transition of terminal row (contract C3)
            $current = DB::table('agent_run_steps')
                ->where('id', $stepId)
                ->value('end_state');

            if ($current !== null && $current !== RunEndState::InProgress->value) {
                Log::warning('RunTraceRecorder: closeStep on already-terminal step', [
                    'step_id' => $stepId,
                    'current_state' => $current,
                    'requested_state' => $endState->value,
                ]);
                return;
            }

            // Enforce reason requirement (contract C2)
            if ($endState->requiresReason() && $reason === null) {
                $reason = 'no reason provided';
                Log::warning('RunTraceRecorder: closeStep missing required reason', [
                    'step_id' => $stepId,
                    'end_state' => $endState->value,
                ]);
            }

            // end_reason is varchar(256); cut multibyte-safely before the terminal
            // UPDATE so strict MySQL/MariaDB cannot refuse the write (research F7).
            $reason = self::cutReason($reason);

            // Compute duration from started_at, clamped to >= 0 (contract C5)
            $endedAt = now();
            $startedAt = DB::table('agent_run_steps')
                ->where('id', $stepId)
                ->value('started_at');

            $durationMs = $this->elapsedMs($startedAt, $endedAt, ['step_id' => $stepId]);

            DB::table('agent_run_steps')
                ->where('id', $stepId)
                ->update([
                    'end_state' => $endState->value,
                    'end_reason' => $reason,
                    'ended_at' => $endedAt->format(self::TIMESTAMP_FORMAT),
                    'duration_ms' => $durationMs,
                    'wait_ms' => $waitMs,
                ]);

            $this->broadcast(fn () => event(new RunStepUpdated($stepId)));
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to close step', [
                'step_id' => $stepId,
                'end_state' => $endState->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Compute the model/tool/confirmation/product latency breakdown for a run
     * (074-latency-metrics FR-005/FR-006/FR-007/FR-010/FR-011).
     *
     * Public, not private -- ResolveAbandonedRunsCommand::handle() (a
     * different class, bypassing closeRun() by design) calls this directly,
     * mirroring the existing enqueueForwarding() precedent used for the same
     * reason.
     *
     * Self-contained: wraps its own body in try/catch so a DB error here can
     * never abort a caller's terminal write (closeRun()'s own inner try/catch
     * already isolates its call; the sweep's per-run loop has no equivalent
     * surrounding try/catch, so this method cannot rely on one).
     *
     * @return array{model_wait_ms: int, tool_exec_ms: int, confirm_wait_ms: int, product_ms: int}
     */
    public function computeLatencyBreakdown(string $runId, int $totalDurationMs): array
    {
        try {
            $modelWaitMs = (int) DB::table('agent_run_actions')
                ->where('run_id', $runId)
                ->where('action_type', ActionType::LlmRequest->value)
                ->sum('duration_ms');

            $toolExecMs = $this->mergedToolExecMs($runId);

            $confirmWaitMs = (int) DB::table('agent_run_steps')
                ->where('run_id', $runId)
                ->sum('wait_ms');

            $productMs = $totalDurationMs - $modelWaitMs - $toolExecMs - $confirmWaitMs;

            if ($productMs < 0) {
                Log::warning('RunTraceRecorder: product_ms clamped to 0', [
                    'run_id' => $runId,
                    'total_duration_ms' => $totalDurationMs,
                    'model_wait_ms' => $modelWaitMs,
                    'tool_exec_ms' => $toolExecMs,
                    'confirm_wait_ms' => $confirmWaitMs,
                    'raw_product_ms' => $productMs,
                ]);
                $productMs = 0;
            }

            return [
                'model_wait_ms' => $modelWaitMs,
                'tool_exec_ms' => $toolExecMs,
                'confirm_wait_ms' => $confirmWaitMs,
                'product_ms' => $productMs,
            ];
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to compute latency breakdown', [
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);

            return [
                'model_wait_ms' => 0,
                'tool_exec_ms' => 0,
                'confirm_wait_ms' => 0,
                'product_ms' => $totalDurationMs,
            ];
        }
    }

    /**
     * Merged-interval union over a run's tool_invocation actions
     * (data-model.md §3): overlapping/adjacent windows are counted once, not
     * summed individually (FR-006).
     *
     * Each interval is [started_at, paused_at ?? ended_at] -- the pre-pause
     * portion only for an action that passed through awaiting_confirmation,
     * so a long confirmation wait afterward never inflates tool_exec_ms.
     * Actions with a null ended_at are skipped (should not occur for a run
     * reaching a terminal state -- flushUnfinishedActions() has already run).
     *
     * Bounded by the existing run_trace.action_row_cap -- no new cap.
     */
    private function mergedToolExecMs(string $runId): int
    {
        $cap = (int) config('llm-client.run_trace.action_row_cap', 500);

        $rows = DB::table('agent_run_actions')
            ->where('run_id', $runId)
            ->where('action_type', ActionType::ToolInvocation->value)
            ->orderBy('started_at')
            ->limit($cap > 0 ? $cap : PHP_INT_MAX)
            ->get(['started_at', 'ended_at', 'paused_at']);

        $intervals = [];
        foreach ($rows as $row) {
            if ($row->ended_at === null) {
                continue;
            }

            $start = \Carbon\Carbon::parse($row->started_at)->getPreciseTimestamp(3);
            $end = \Carbon\Carbon::parse($row->paused_at ?? $row->ended_at)->getPreciseTimestamp(3);

            if ($end < $start) {
                continue;
            }

            $intervals[] = [$start, $end];
        }

        if (empty($intervals)) {
            return 0;
        }

        // Already sorted by started_at from the query, but sort defensively --
        // paused_at/ended_at substitution can reorder start-adjacent rows.
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);

        $totalMs = 0;
        [$mergedStart, $mergedEnd] = $intervals[0];

        for ($i = 1; $i < count($intervals); $i++) {
            [$start, $end] = $intervals[$i];

            if ($start <= $mergedEnd) {
                $mergedEnd = max($mergedEnd, $end);
            } else {
                $totalMs += $mergedEnd - $mergedStart;
                [$mergedStart, $mergedEnd] = [$start, $end];
            }
        }

        $totalMs += $mergedEnd - $mergedStart;

        return $totalMs;
    }

    /**
     * Push a fresh run summary to its owner when something the summary
     * derives from changed without a write to the run row itself (a
     * question to the user opening or being resolved flips
     * `awaiting_user`). Never throws.
     */
    public function announceRunChanged(?string $runId): void
    {
        if ($runId === null || !$this->enabled()) {
            return;
        }

        $this->broadcast(fn () => event(new RunUpdated($runId)));
        $this->nudgeProgress($runId);
    }

    /**
     * Ask for a progress update for the run. Called straight after the
     * broadcast and independent of it (a failed broadcast must not skip it),
     * in its own try/catch: it can never change what the caller does.
     */
    private function nudgeProgress(string $runId): void
    {
        try {
            app(RunProgressNudge::class)->nudge($runId);
        } catch (\Throwable $e) {
            // The nudge never throws; this is the caller's own guarantee.
        }
    }

    /**
     * Close a run with an end state, computing step_count and duration_ms in the same UPDATE (contract C4).
     */
    public function closeRun(
        ?string $runId,
        RunEndState $endState,
        ?string $reason = null,
        ?string $replyMessageId = null,
    ): void {
        if ($runId === null || !$this->enabled()) {
            return;
        }

        try {
            // Check for re-transition of terminal row (contract C3)
            $current = DB::table('agent_runs')
                ->where('id', $runId)
                ->value('end_state');

            if ($current !== null && $current !== RunEndState::InProgress->value) {
                Log::warning('RunTraceRecorder: closeRun on already-terminal run', [
                    'run_id' => $runId,
                    'current_state' => $current,
                    'requested_state' => $endState->value,
                ]);
                return;
            }

            // Enforce reason requirement (contract C2)
            if ($endState->requiresReason() && $reason === null) {
                $reason = 'no reason provided';
                Log::warning('RunTraceRecorder: closeRun missing required reason', [
                    'run_id' => $runId,
                    'end_state' => $endState->value,
                ]);
            }

            // end_reason is varchar(256); cut multibyte-safely before the terminal
            // UPDATE so strict MySQL/MariaDB cannot refuse the write (research F7).
            $reason = self::cutReason($reason);

            // Compute step_count from current steps
            $stepCount = (int) DB::table('agent_run_steps')
                ->where('run_id', $runId)
                ->count();

            // Compute duration from started_at, clamped to >= 0 (contract C5)
            $endedAt = now();
            $startedAt = DB::table('agent_runs')
                ->where('id', $runId)
                ->value('started_at');

            $durationMs = $this->elapsedMs($startedAt, $endedAt, ['run_id' => $runId]);

            // Clamp run duration upward to at least the sum of its steps (contract C6, SC-012)
            $stepDurationSum = (int) DB::table('agent_run_steps')
                ->where('run_id', $runId)
                ->sum('duration_ms');

            if ($durationMs < $stepDurationSum) {
                Log::warning('RunTraceRecorder: run duration clamped upward to sum of step durations', [
                    'run_id' => $runId,
                    'raw_duration_ms' => $durationMs,
                    'step_duration_sum' => $stepDurationSum,
                ]);
                $durationMs = $stepDurationSum;
            }

            // Flush in-progress actions to 'unfinished' before the run's terminal UPDATE (contract C17).
            $this->flushUnfinishedActions($runId);

            // Single UPDATE for end_state, step_count, duration_ms (contract C4), isolated in its
            // own inner try/catch so a throw here can never prevent enqueueForwarding() (below)
            // from running -- FR-007's *reverse* direction. This repo has hit exactly this failure
            // shape before: per the 070-run-execution-graph feature, a call left inside the
            // method's single outer catch was silently swallowed by an unrelated failure; the fix
            // there -- and here -- is to give the call its own inner try/catch, positioned so it
            // always runs regardless of what happens elsewhere in the method, mirroring
            // enqueueForwarding()'s and broadcast()'s own isolation immediately below.
            try {
                $breakdown = $this->computeLatencyBreakdown($runId, $durationMs);

                DB::table('agent_runs')
                    ->where('id', $runId)
                    ->update([
                        'end_state' => $endState->value,
                        'end_reason' => $reason,
                        'ended_at' => $endedAt->format(self::TIMESTAMP_FORMAT),
                        'duration_ms' => $durationMs,
                        'step_count' => $stepCount,
                        'model_wait_ms' => $breakdown['model_wait_ms'],
                        'tool_exec_ms' => $breakdown['tool_exec_ms'],
                        'confirm_wait_ms' => $breakdown['confirm_wait_ms'],
                        'product_ms' => $breakdown['product_ms'],
                        // A terminal run is over: nothing may still claim it
                        // (data-model §1 invariant).
                        'resume_state' => null,
                        'dispatch_id' => null,
                        'lease_holder' => null,
                    ]);
            } catch (\Throwable $e) {
                Log::warning('RunTraceRecorder: failed to update run terminal state', [
                    'run_id' => $runId,
                    'end_state' => $endState->value,
                    'error' => $e->getMessage(),
                ]);
            }

            // The fallback release (US2): a reservation admit() placed for
            // this run may never reach MetricsRecorder::recordUsage()'s own
            // reconciliation -- the run can close from a different
            // request/job than the one that admitted the work (a
            // conversation resumed after a confirmation pause), where a
            // freshly-scoped BudgetGate's in-memory reservationIds memo
            // would be empty even though a reservation genuinely exists.
            // Looked up by run_id directly and released straight through
            // ReservationLedger -- deliberately bypassing BudgetGate
            // entirely, since there is no per-instance state here to route
            // through. Isolated in its own inner try/catch, matching this
            // method's own established isolation discipline (see the
            // comment on the terminal UPDATE above): a release failure here
            // must never suppress enqueueForwarding() below.
            try {
                $reservation = CostReservation::where('run_id', $runId)
                    ->where('status', CostReservation::STATUS_HELD)
                    ->first();

                if ($reservation !== null) {
                    app(ReservationLedger::class)->release($reservation);
                }
            } catch (\Throwable $e) {
                Log::warning('RunTraceRecorder: failed to release the fallback reservation for a closed run', [
                    'run_id' => $runId,
                    'error' => $e->getMessage(),
                ]);
            }

            // The task this run is the root of ends with it. Isolated like
            // the writes above: a task-budget failure must never suppress
            // forwarding or the broadcast below.
            try {
                app(TaskBudgetService::class)->rootRunClosed($runId, $endState, $reason);
            } catch (\Throwable $e) {
                Log::warning('RunTraceRecorder: failed to end the task of a closed run', [
                    'run_id' => $runId,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->enqueueForwarding($runId);

            $this->broadcast(fn () => event(new RunUpdated($runId)));
            $this->nudgeProgress($runId);

            // Link reply message if provided (done after the run close so the run is terminal first)
            if ($replyMessageId !== null) {
                $this->linkMessage($runId, $replyMessageId, RunRelation::Reply);
            }
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to close run', [
                'run_id' => $runId,
                'end_state' => $endState->value,
                'error' => $e->getMessage(),
            ]);
        } finally {
            Context::forget('run_id');
        }
    }

    /**
     * Associate a message with a run.
     * Silently replaces an existing association for the same (run, relation) pair.
     */
    public function linkMessage(
        ?string $runId,
        string $messageId,
        RunRelation $relation,
    ): void {
        if ($runId === null || !$this->enabled()) {
            return;
        }

        try {
            $assocId = (string) Str::uuid();

            // Delete any existing association for this (run_id, relation) pair, then insert.
            DB::table('agent_run_messages')
                ->where('run_id', $runId)
                ->where('relation', $relation->value)
                ->delete();

            DB::table('agent_run_messages')->insert([
                'id' => $assocId,
                'run_id' => $runId,
                'message_id' => $messageId,
                'relation' => $relation->value,
                'created_at' => now()->format(self::TIMESTAMP_FORMAT),
            ]);
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to link message', [
                'run_id' => $runId,
                'message_id' => $messageId,
                'relation' => $relation->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Record a unit of work that a spending ceiling refused.
     *
     * One implementation for every kind of refusal — interactive, resumed,
     * deferred, and system-initiated alike — so operator visibility does not
     * depend on which entry path was blocked. The row is opened and closed in
     * the same breath: the work never started, so there is no step, no action,
     * and no message to link, and asserting that emptiness is how a reviewer
     * can tell a refusal apart from a run that began and was abandoned.
     *
     * Two behaviours the signature exists for:
     *
     *  - $existingRunId is the resumed path. A conversation resumed after a
     *    confirmation pause arrives with a run already open in the message's
     *    tool_data, so a refusal there CLOSES that run rather than opening a
     *    second one. One refused unit of work is always exactly one row.
     *  - When run tracing is switched off, openRun() writes nothing and
     *    returns null. The refusal then falls back to a warning log carrying
     *    the same reason, scope, and work kind, so a spending stop never
     *    becomes invisible as a side effect of an unrelated feature flag.
     *
     * The whole body is defensive, in this file's established style: a
     * failure to record a refusal must never convert a ceiling stop into
     * some other, unrelated error on the caller's path.
     *
     * @return string|null the run id that carries the refusal, or null when
     *                     none could be written.
     */
    public function recordRefusedRun(
        ?string $userId,
        ?string $conversationId,
        ?string $source,
        string $reason,
        BudgetWorkKind $kind,
        ?string $existingRunId = null,
    ): ?string {
        try {
            if ($existingRunId !== null) {
                $this->closeRun($existingRunId, RunEndState::StoppedEarly, $reason);

                return $existingRunId;
            }

            // agent_runs.user_id is not nullable, and a null user means work
            // with no owner to attribute a run to (an embedding generated
            // outside any user's request, say). Logged rather than dropped.
            if ($userId === null) {
                $this->logUnrecordedRefusal($userId, $conversationId, $source, $reason, $kind, 'no user to attribute the run to');

                return null;
            }

            $runKind = match ($kind) {
                BudgetWorkKind::Interactive, BudgetWorkKind::Resumed => RunKind::Interactive,
                default => RunKind::SystemInitiated,
            };

            $runId = $this->openRun($runKind, $userId, $conversationId, $source);

            if ($runId === null) {
                $this->logUnrecordedRefusal($userId, $conversationId, $source, $reason, $kind, 'run tracing is disabled or the write failed');

                return null;
            }

            // Closed immediately, with no step opened: nothing ran.
            $this->closeRun($runId, RunEndState::StoppedEarly, $reason);

            return $runId;
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to record refused run', [
                'user_id' => $userId,
                'conversation_id' => $conversationId,
                'source' => $source,
                'work_kind' => $kind->value,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function logUnrecordedRefusal(
        ?string $userId,
        ?string $conversationId,
        ?string $source,
        string $reason,
        BudgetWorkKind $kind,
        string $why,
    ): void {
        Log::warning('Spending ceiling refused work; no run record could be written', [
            'why' => $why,
            'user_id' => $userId,
            'conversation_id' => $conversationId,
            'source' => $source,
            'work_kind' => $kind->value,
            'reason' => $reason,
        ]);
    }

    /**
     * Convenience for one-call system-initiated work (FR-012).
     * Opens run + single step, brackets $work as an action (FR-014), closes both from the callable's outcome,
     * and rethrows the callable's exception unchanged after recording `failed`.
     *
     * The action opens after openStep() and resolves before closeStep()/closeRun() (C26),
     * so flushUnfinishedActions() never observes it open.
     */
    public function traceSystemRun(
        string $source,
        string $userId,
        ?string $conversationId,
        callable $work,
        ActionType $actionType = ActionType::LlmRequest,
        ?string $target = null,
    ): mixed {
        // The gate runs FIRST — before openRun(), not between openRun() and
        // $work. Two reasons, both from the shape of this method:
        //
        //  - the catch below closes the run as `failed` with the exception
        //    message, so a refusal caught there would be filed as a failure
        //    rather than the stop it is; and
        //  - admit() writes its own refusal record, so gating after openRun()
        //    leaves two rows behind for one refused unit of work.
        //
        // Gating here leaves exactly one row, closed stopped_early, written by
        // the one implementation that writes every refusal record — and the
        // model is never reached. BudgetGate is resolved from the container
        // lazily rather than injected, to avoid a circular binding with this
        // class, which BudgetGate itself depends on.
        app(BudgetGate::class)->admit(
            $userId,
            BudgetWorkKind::SystemInitiated,
            $conversationId,
            $source,
        );

        // The ambient run id belonging to whatever is already running.
        //
        // This method is now reached from *inside* live work as well as from
        // the top of a background job — an embedding built while a turn
        // assembles its context, a condensation during one, title generation
        // at the end of one. openRun() overwrites the ambient id and
        // closeRun() clears it outright, so without this save-and-restore a
        // nested system run would leave the enclosing turn with no run id at
        // all, and every record it wrote afterwards would be unattributed.
        $enclosingRunId = Context::get('run_id');

        $runId = $this->openRun(
            RunKind::SystemInitiated,
            $userId,
            $conversationId,
            $source,
        );
        $stepId = null;
        if ($runId !== null) {
            $stepId = $this->openStep($runId);
        }

        // Open action for the callable (FR-014, D12).
        $actionId = null;
        if ($stepId !== null) {
            $actionId = $this->openAction($stepId, $actionType, $target);
        }

        try {
            $result = $work();

            if ($runId !== null) {
                // Close action Success before closeStep/closeRun (C26).
                if ($actionId !== null) {
                    $this->closeAction($actionId, ActionOutcome::Success);
                }
                if ($stepId !== null) {
                    $this->closeStep($stepId, RunEndState::Completed);
                }
                $this->closeRun($runId, RunEndState::Completed);
            }

            return $result;
        } catch (\Throwable $e) {
            if ($runId !== null) {
                // Close action Failure before closeStep/closeRun (C26).
                if ($actionId !== null) {
                    $this->closeAction($actionId, ActionOutcome::Failure, $e->getMessage());
                }
                if ($stepId !== null) {
                    $this->closeStep($stepId, RunEndState::Failed, $e->getMessage());
                }
                $this->closeRun($runId, RunEndState::Failed, $e->getMessage());
            }
            throw $e;
        } finally {
            // Hand the enclosing run its id back. Nothing to restore when this
            // was top-level work, which is the case closeRun() already handles
            // correctly by clearing the slot outright.
            if ($enclosingRunId !== null && $runId !== null) {
                Context::add('run_id', $enclosingRunId);
            }
        }
    }

    /**
     * Elapsed milliseconds from a stored start timestamp to $endedAt, clamped to >= 0
     * (contract C5). A negative raw value means the wall clock moved backwards mid-run;
     * it is clamped and logged, and both endpoints stay on the row so the raw figures
     * remain auditable (data-model.md §3).
     */
    private function elapsedMs(?string $startedAt, CarbonInterface $endedAt, array $logContext): int
    {
        if ($startedAt === null) {
            return 0;
        }

        // Truncated, not rounded: a rounded-up step duration could exceed the real
        // elapsed time and out-total its own run.
        $rawMs = (int) \Carbon\Carbon::parse($startedAt)->diffInMilliseconds($endedAt, false);

        if ($rawMs < 0) {
            Log::warning('RunTraceRecorder: negative duration clamped to 0', $logContext + [
                'raw_duration_ms' => $rawMs,
            ]);

            return 0;
        }

        return $rawMs;
    }

    /**
     * Check if tracing is enabled via config.
     */
    protected function enabled(): bool
    {
        return (bool) config('llm-client.run_trace.enabled', true);
    }

    /**
     * Open a new action within a step.
     *
     * @return string|null The new action id, or null if tracing is off, the step is null,
     *                     the run's action cap is exceeded, or the write failed.
     */
    public function openAction(
        ?string $stepId,
        ActionType $actionType,
        ?string $target = null,
        ?string $attemptGroupId = null,
        ?string $parentActionId = null,
        ?string $toolCallId = null,
    ): ?string {
        if ($stepId === null || !$this->enabled()) {
            return null;
        }

        try {
            // Look up run_id from the step row (denormalized for query efficiency).
            $runId = (string) DB::table('agent_run_steps')
                ->where('id', $stepId)
                ->value('run_id');

            if ($runId === null) {
                return null;
            }

            // Per-run action count cap check (contract C14).
            $cap = (int) config('llm-client.run_trace.action_row_cap', 500);
            if ($cap > 0) {
                $count = (int) DB::table('agent_run_actions')
                    ->where('run_id', $runId)
                    ->count();

                if ($count >= $cap) {
                    Log::warning('RunTraceRecorder: action row cap exceeded', [
                        'run_id' => $runId,
                        'cap' => $cap,
                        'current' => $count,
                    ]);
                    return null;
                }
            }

            $actionId = (string) Str::uuid();
            $now = now()->format(self::TIMESTAMP_FORMAT);

            DB::table('agent_run_actions')->insert([
                'id' => $actionId,
                'run_id' => $runId,
                'step_id' => $stepId,
                'action_type' => $actionType->value,
                'target' => $target,
                'attempt_group_id' => $attemptGroupId,
                'parent_action_id' => $parentActionId,
                'tool_call_id' => $toolCallId === null ? null : mb_substr($toolCallId, 0, 255),
                'outcome' => ActionOutcome::InProgress->value,
                'failure_reason' => null,
                'paused_at' => null,
                'started_at' => $now,
                'ended_at' => null,
                'duration_ms' => null,
                'content' => null,
                'created_at' => $now,
            ]);

            $this->broadcast(fn () => event(new RunActionUpdated($actionId)));

            return $actionId;
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to open action', [
                'step_id' => $stepId,
                'action_type' => $actionType->value,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Close an action with an outcome.
     *
     * $content is passed through ContentSanitizer before persistence (FR-006, FR-007).
     * $target is NOT sanitized or truncated (FR-016) — it is set at open and never rewritten.
     * Null $actionId is accepted and returns void (contract C1).
     */
    public function closeAction(
        ?string $actionId,
        ActionOutcome $outcome,
        ?string $failureReason = null,
        ?string $content = null,
    ): void {
        if ($actionId === null || !$this->enabled()) {
            return;
        }

        try {
            $current = DB::table('agent_run_actions')
                ->where('id', $actionId)
                ->value('outcome');

            if ($current === null) {
                return;
            }

            // Suspend path: AwaitingConfirmation stamps paused_at and leaves ended_at/duration_ms null.
            if ($outcome === ActionOutcome::AwaitingConfirmation) {
                // Only transition from in_progress to awaiting_confirmation.
                if ($current !== ActionOutcome::InProgress->value) {
                    Log::warning('RunTraceRecorder: closeAction AwaitingConfirmation from non-in_progress state', [
                        'action_id' => $actionId,
                        'current_state' => $current,
                    ]);
                    return;
                }

                $suspend = [
                    'outcome' => ActionOutcome::AwaitingConfirmation->value,
                    'paused_at' => now()->format(self::TIMESTAMP_FORMAT),
                ];

                // Content describing what the action waits on (e.g. a
                // question to the user) is visible while it waits; without
                // any, existing content is left untouched.
                if ($content !== null) {
                    $suspend['content'] = $this->sanitizer->prepare($content);
                }

                DB::table('agent_run_actions')
                    ->where('id', $actionId)
                    ->update($suspend);

                $this->broadcast(fn () => event(new RunActionUpdated($actionId)));

                return;
            }

            // Resolve path: transitioning from awaiting_confirmation to Success/Failure (C23).
            $resolvingPaused = $current === ActionOutcome::AwaitingConfirmation->value;

            // Terminal-state guard (C16): refuse to transition an already-terminal action.
            // AwaitingConfirmation is the sole exception (C23).
            if (!$resolvingPaused) {
                $currentOutcome = ActionOutcome::from($current);
                if ($currentOutcome->isTerminal()) {
                    Log::warning('RunTraceRecorder: closeAction on already-terminal action', [
                        'action_id' => $actionId,
                        'current_state' => $current,
                        'requested_state' => $outcome->value,
                    ]);
                    return;
                }
            }

            // When resolving from awaiting_confirmation, only Success or Failure are permitted (C23).
            if ($resolvingPaused && $outcome !== ActionOutcome::Success && $outcome !== ActionOutcome::Failure) {
                Log::warning('RunTraceRecorder: closeAction from awaiting_confirmation to non-terminal', [
                    'action_id' => $actionId,
                    'requested_state' => $outcome->value,
                ]);
                return;
            }

            // Enforce reason requirement.
            if ($outcome->requiresReason() && $failureReason === null) {
                $failureReason = 'no reason provided';
                Log::warning('RunTraceRecorder: closeAction missing required failure_reason', [
                    'action_id' => $actionId,
                ]);
            }

            // Compute duration.
            $endedAt = now();
            $startedAt = DB::table('agent_run_actions')
                ->where('id', $actionId)
                ->value('started_at');

            if ($resolvingPaused) {
                // Exclude the [paused_at, resume] window from duration (C24).
                $pausedAt = DB::table('agent_run_actions')
                    ->where('id', $actionId)
                    ->value('paused_at');

                // Duration = (paused_at - started_at) + (endedAt - now_as_resume)
                // The "resume" point is the current now() — the pause was broken when we entered this close.
                $durationMs = 0;
                if ($startedAt && $pausedAt) {
                    $prePauseMs = $this->elapsedMs($startedAt, \Carbon\Carbon::parse($pausedAt), [
                        'action_id' => $actionId,
                        'phase' => 'pre_pause',
                    ]);
                    // Post-resume portion: from now() (resume) to now() (close) — effectively 0 in practice,
                    // but we measure it correctly.
                    $resumeTime = $endedAt;
                    $postResumeMs = $this->elapsedMs($resumeTime->format(self::TIMESTAMP_FORMAT), $endedAt, [
                        'action_id' => $actionId,
                        'phase' => 'post_resume',
                    ]);
                    $durationMs = $prePauseMs + $postResumeMs;
                }
            } else {
                $durationMs = $this->elapsedMs($startedAt, $endedAt, ['action_id' => $actionId]);
            }

            // Sanitize content (contract C15).
            if ($content !== null) {
                $content = $this->sanitizer->prepare($content);
            }

            DB::table('agent_run_actions')
                ->where('id', $actionId)
                ->update([
                    'outcome' => $outcome->value,
                    'failure_reason' => $failureReason,
                    'ended_at' => $endedAt->format(self::TIMESTAMP_FORMAT),
                    'duration_ms' => $durationMs,
                    'content' => $content,
                ]);

            $this->broadcast(fn () => event(new RunActionUpdated($actionId)));
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to close action', [
                'action_id' => $actionId,
                'outcome' => $outcome->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Close an action that a process other than its opener found interrupted
     * (a lost model call, an outcome-unknown tool, a reused helper result).
     * The action ends at the moment its work last showed signs of life, not
     * at the moment the interruption was noticed:
     * ended_at = min(max($workEndedAt, started_at), now()), and duration_ms
     * is ended_at minus started_at. Only an in_progress action is closed; a
     * null id, disabled tracing, an action waiting on a person, or an
     * already-terminal one writes nothing. Never throws.
     */
    public function closeInterruptedAction(
        ?string $actionId,
        ActionOutcome $outcome,
        ?string $failureReason,
        CarbonInterface $workEndedAt,
    ): void {
        if ($actionId === null || !$this->enabled()) {
            return;
        }

        try {
            $row = DB::table('agent_run_actions')
                ->where('id', $actionId)
                ->first(['outcome', 'started_at']);

            if ($row === null) {
                return;
            }

            if ($row->outcome !== ActionOutcome::InProgress->value) {
                Log::warning('RunTraceRecorder: closeInterruptedAction on a non-in_progress action', [
                    'action_id' => $actionId,
                    'current_state' => $row->outcome,
                    'requested_state' => $outcome->value,
                ]);
                return;
            }

            if ($outcome->requiresReason() && $failureReason === null) {
                $failureReason = 'no reason provided';
            }

            $startedAt = \Carbon\Carbon::parse($row->started_at);
            $endedAt = \Carbon\Carbon::instance($workEndedAt);
            if ($endedAt->lessThan($startedAt)) {
                $endedAt = $startedAt->copy();
            }
            $now = now();
            if ($endedAt->greaterThan($now)) {
                $endedAt = $now->copy();
            }

            $durationMs = max(0, (int) $startedAt->diffInMilliseconds($endedAt, false));

            $updated = DB::table('agent_run_actions')
                ->where('id', $actionId)
                ->where('outcome', ActionOutcome::InProgress->value)
                ->update([
                    'outcome' => $outcome->value,
                    'failure_reason' => $failureReason,
                    'ended_at' => $endedAt->format(self::TIMESTAMP_FORMAT),
                    'duration_ms' => $durationMs,
                ]);

            if ($updated > 0) {
                $this->broadcast(fn () => event(new RunActionUpdated($actionId)));
            }
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to close interrupted action', [
                'action_id' => $actionId,
                'outcome' => $outcome->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Replace the content of an action that is still waiting on a person
     * (outcome awaiting_confirmation), e.g. once a question has been
     * delivered and how it was presented is known. Only `content` changes;
     * it is sanitized and capped exactly as closeAction()'s suspend path
     * stores it. An action that is not waiting, a null or unknown id, or
     * disabled tracing writes nothing and announces nothing. Never throws.
     */
    public function updateSuspendedActionContent(?string $actionId, string $content): void
    {
        if ($actionId === null || !$this->enabled()) {
            return;
        }

        try {
            $affected = DB::table('agent_run_actions')
                ->where('id', $actionId)
                ->where('outcome', ActionOutcome::AwaitingConfirmation->value)
                ->update(['content' => $this->sanitizer->prepare($content)]);

            if ($affected !== 1) {
                return;
            }

            $this->broadcast(fn () => event(new RunActionUpdated($actionId)));
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to update a suspended action\'s content', [
                'action_id' => $actionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Write an already-finished action in a single INSERT, with explicit timestamps.
     *
     * @return string|null The action id, or null on no-op/failure.
     */
    public function recordCompletedAction(
        ?string $stepId,
        ActionType $actionType,
        ActionOutcome $outcome,
        \DateTimeInterface $startedAt,
        \DateTimeInterface $endedAt,
        ?string $target = null,
        ?string $attemptGroupId = null,
        ?string $parentActionId = null,
        ?string $failureReason = null,
        ?string $content = null,
    ): ?string {
        if ($stepId === null || !$this->enabled()) {
            return null;
        }

        try {
            $runId = (string) DB::table('agent_run_steps')
                ->where('id', $stepId)
                ->value('run_id');

            if ($runId === null) {
                return null;
            }

            // Per-run cap check (C14).
            $cap = (int) config('llm-client.run_trace.action_row_cap', 500);
            if ($cap > 0) {
                $count = (int) DB::table('agent_run_actions')
                    ->where('run_id', $runId)
                    ->count();

                if ($count >= $cap) {
                    Log::warning('RunTraceRecorder: action row cap exceeded (recordCompletedAction)', [
                        'run_id' => $runId,
                        'cap' => $cap,
                    ]);
                    return null;
                }
            }

            // Compute duration from caller's measured times, never the write time (C25).
            $durationMs = $this->elapsedMs($startedAt->format(self::TIMESTAMP_FORMAT), \Carbon\Carbon::instance($endedAt), [
                'method' => 'recordCompletedAction',
            ]);

            // Enforce reason requirement.
            if ($outcome->requiresReason() && $failureReason === null) {
                $failureReason = 'no reason provided';
            }

            // Sanitize content (C15).
            if ($content !== null) {
                $content = $this->sanitizer->prepare($content);
            }

            $actionId = (string) Str::uuid();
            $now = now()->format(self::TIMESTAMP_FORMAT);

            DB::table('agent_run_actions')->insert([
                'id' => $actionId,
                'run_id' => $runId,
                'step_id' => $stepId,
                'action_type' => $actionType->value,
                'target' => $target,
                'attempt_group_id' => $attemptGroupId,
                'parent_action_id' => $parentActionId,
                'outcome' => $outcome->value,
                'failure_reason' => $failureReason,
                'paused_at' => null,
                'started_at' => $startedAt->format(self::TIMESTAMP_FORMAT),
                'ended_at' => $endedAt->format(self::TIMESTAMP_FORMAT),
                'duration_ms' => $durationMs,
                'content' => $content,
                'created_at' => $now,
            ]);

            return $actionId;
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to record completed action', [
                'step_id' => $stepId,
                'action_type' => $actionType->value,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Flush all in-progress actions under a run to 'unfinished'.
     * Called from closeRun() — not called independently.
     * Never touches rows in 'awaiting_confirmation' (FR-015, C22).
     */
    public function flushUnfinishedActions(?string $runId): void
    {
        if ($runId === null || !$this->enabled()) {
            return;
        }

        try {
            $timeoutMinutes = (int) config('llm-client.run_trace.action_timeout_minutes', 5);
            $now = now();

            // Fetch all in_progress actions for this run (C22: only 'in_progress', never 'awaiting_confirmation').
            $actions = DB::table('agent_run_actions')
                ->where('run_id', $runId)
                ->where('outcome', ActionOutcome::InProgress->value)
                ->get();

            if ($actions->isEmpty()) {
                return;
            }

            foreach ($actions as $action) {
                $startedAt = \Carbon\Carbon::parse($action->started_at);
                $durationMs = $this->elapsedMs($action->started_at, $now, [
                    'action_id' => $action->id,
                ]);

                $failureReason = null;

                // Check 5-minute timeout (FR-009).
                if ($startedAt->diffInMinutes($now) >= $timeoutMinutes) {
                    $failureReason = sprintf('action exceeded %d-minute timeout', $timeoutMinutes);
                }

                DB::table('agent_run_actions')
                    ->where('id', $action->id)
                    ->update([
                        'outcome' => ActionOutcome::Unfinished->value,
                        'failure_reason' => $failureReason,
                        'ended_at' => $now->format(self::TIMESTAMP_FORMAT),
                        'duration_ms' => $durationMs,
                    ]);
            }
        } catch (\Throwable $e) {
            Log::warning('RunTraceRecorder: failed to flush unfinished actions', [
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
