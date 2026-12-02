<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Events\DelegationUpdated;
use ClarionApp\LlmClient\Exceptions\SchemaValidationError;
use ClarionApp\LlmClient\Jobs\RunDelegationBatchMemberJob;
use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\AgentHelperAssignment;
use ClarionApp\LlmClient\Models\CapabilityOffering;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\ValueObjects\ActionOutcome;
use ClarionApp\LlmClient\ValueObjects\ActionType;
use ClarionApp\LlmClient\ValueObjects\ModelRole;
use ClarionApp\LlmClient\ValueObjects\ResumeCaller;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The single write path for a delegated task hand-off (data-model.md §5,
 * research.md D1/D3/D4/D5/D6/D7/D8). Mirrors AgentHelperService's role as
 * the sole owner of its own table.
 *
 * Bounding (D3) caps the nested run() call's own iterations/deadline;
 * depth (D4) is computed, stored, and refused on before the nested call is
 * ever made; a try/catch/finally wraps the nested run() call itself -- the
 * catch (D5) maps any thrown exception to a terminal 'failed' Delegation
 * and a structured failure result instead of letting it propagate to the
 * parent's own loop, while the finally block unconditionally restores the
 * ambient run id (D6) regardless of which of try/catch ran.
 *
 * 101-parallel-subagent-execution split this method's original body into
 * four private extractions -- resolveAndValidate() (refusal checks +
 * depth), createDelegationRow() (the ephemeral helper Conversation, the
 * Delegation row, and the ActionType::Delegation action open), and
 * runDelegatedTask() (composing the seed message, the nested run() call,
 * and every outcome-to-result mapping) -- plus one new public entry point,
 * runBatchMember(), so delegateBatch()/RunDelegationBatchMemberJob can
 * reuse the identical row-creation and per-member execution paths a solo
 * delegate() call already used, without a second, independently-maintained
 * copy of either recipe (contracts §1, research.md D1/D2).
 */
class DelegationService
{
    /** research.md D4 layer 2: the shared grace period added on top of a
     *  batch member's own max_seconds bound before joinWait() gives up and
     *  force-finalizes it -- see joinWait()'s own doc. Public: also reused
     *  by RunDelegationBatchMemberJob::retryUntil() so a member's own
     *  admission-retry window (via the job's deliberate release() calls)
     *  is sized consistently with the SAME bound the parent's own
     *  join-wait already applies to it, rather than two independently
     *  maintained numbers that could drift apart. */
    public const JOIN_WAIT_GRACE_SECONDS = 5;

    private ContentSanitizer $contentSanitizer;

    public function __construct(
        private readonly AgentQuery $agentQuery,
        private readonly AgentLoopService $agentLoopService,
        private readonly RunTraceRecorder $runTraceRecorder,
        ?ContentSanitizer $contentSanitizer = null,
    ) {
        $this->contentSanitizer = $contentSanitizer ?? app(ContentSanitizer::class);
    }

    /**
     * $managedTaskId/$partId (103-manager-agent, Grounding note item 1):
     * optional, stamped onto the created Delegation row unchanged. Every
     * pre-existing caller passes neither (both null) -- only
     * ManagerService::assignPart() passes non-null values, for the
     * assign_part meta-tool's own solo path.
     *
     * @return array<string, mixed> JSON-encodable -- either a refusal
     *   (`{"error": ..., "message": ...}`, nothing written) or the
     *   completed-delegation result shape (contracts/
     *   delegation-protocol-meta-tool.md).
     */
    public function delegate(Conversation $parentConversation, string $helperAgentId, string $task, ?string $context, ?string $managedTaskId = null, ?string $partId = null, ?string $taskBudgetId = null, ?string $resumeDriver = null): array
    {
        $resolved = $this->resolveAndValidate($parentConversation, $helperAgentId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        // 103-manager-agent (T067, Grounding note item 2, research.md
        // D2/D10): an explicitly-passed managedTaskId (assign_part's own
        // direct call) always wins; otherwise inherit whatever
        // resolveAndValidate() found via the SAME enclosing-delegation
        // lookup depth already uses -- propagated unconditionally, for
        // every delegation everywhere, not only ones built from a
        // channel='managed-task' conversation directly.
        $effectiveManagedTaskId = $managedTaskId ?? $resolved['inheritedManagedTaskId'];

        $delegation = $this->createDelegationRow(
            $parentConversation,
            $resolved['helperAgent'],
            $resolved['depth'],
            $task,
            $context,
            'in_progress',
            null,
            $effectiveManagedTaskId,
            $partId,
            'delegate_to_helper',
            $taskBudgetId,
        );

        $helperConversation = Conversation::find($delegation->helper_conversation_id);

        return $this->runDelegatedTask($delegation, $resolved['helperAgent'], $helperConversation, null, $resumeDriver);
    }

    /**
     * 109-agent-as-capability (Phase 3/US1, data-model.md §6, research.md
     * D5): the one new public entry point letting a capability-offering
     * `execute_operation` call reuse this class's own existing, unmodified
     * write path -- createDelegationRow()/runDelegatedTask() -- rather than
     * a second, independently-maintained copy of either recipe.
     *
     * Eligibility is the one genuine fork from delegate()'s own
     * resolveAndValidate(): a CapabilityOffering-based check (offering
     * still active AND its caller_agent_id matches the calling
     * conversation's own bound agent) instead of an
     * AgentHelperAssignment-based one. Re-confirmed LIVE here, via a fresh
     * lookup by id -- never trusted from whatever state the caller's own
     * earlier CapabilityOffering::find($operationId) lookup happened to
     * see (mutation-checklist row 7) -- so a withdrawal racing an
     * in-flight dispatch is caught at the one moment that actually matters:
     * immediately before the nested call is made.
     *
     * Depth: the SAME single-hop enclosing-Delegation lookup
     * resolveAndValidate() already uses -- depth is chain-wide, not per
     * edge type (research.md D3/D4). The full ancestor walk for the
     * agent-identity cycle backstop is deferred to Phase 5/US3.
     *
     * On eligibility/depth failure, returns the plain {"error": "..."}
     * shape (never a raw internal rejection). On success, calls the
     * existing, unmodified createDelegationRow() (composing the seed
     * message from $input ALONE -- $context is null, so
     * composeSeedMessage()'s own existing "(none provided)" branch fires
     * automatically, with no new formatting code needed -- and passing
     * origin: 'capability_offering') then runDelegatedTask() unchanged, and
     * translates the resulting six-field delegation result into
     * execute_operation's own shape (contracts/capability-agent-call.md).
     *
     * @return array<string, mixed> JSON-encodable -- either
     *   {"error": "..."} or the offered agent's own raw output content.
     */
    public function invokeAsCapability(Conversation $callerConversation, CapabilityOffering $offering, string $input): array
    {
        $fresh = CapabilityOffering::find($offering->id);

        if ($fresh === null || $fresh->caller_agent_id !== $callerConversation->agent_id) {
            return ['error' => 'This capability is no longer available.'];
        }

        $ownerUserId = (string) $callerConversation->user_id;
        $offeredAgent = $this->agentQuery->findAgent($ownerUserId, $fresh->offered_agent_id);

        if ($offeredAgent === null || $offeredAgent->is_active === false) {
            return ['error' => 'This capability is no longer available.'];
        }

        // D4: depth, computed and enforced -- identical recipe to
        // resolveAndValidate()'s own single-hop lookup. agent_delegations
        // has no created_at column (data-model.md §1 of 098), so
        // latest('started_at') is required, never a bare latest().
        $enclosingDelegation = Delegation::where('helper_conversation_id', $callerConversation->id)
            ->latest('started_at')
            ->first();
        $depth = $enclosingDelegation !== null ? $enclosingDelegation->depth + 1 : 1;

        if ($depth > config('llm-client.delegation.max_chain_depth', 5)) {
            return ['error' => 'This delegation chain has reached its maximum depth and cannot delegate any further.'];
        }

        // 110-delegation-deadlock-timeout (Phase 4/US2, research.md D1,
        // contracts/delegation-chain-bounds.md §1): the identical
        // chain-time bound resolveAndValidate() enforces, applied to
        // invokeAsCapability()'s own caller conversation -- checked after
        // depth, before the identity-cycle backstop below, mirroring the
        // same ordering (data-model.md "Validation rules"). Returns before
        // createDelegationRow() is ever reached, exactly like the depth
        // and identity refusals in this method already do.
        $chainRootStartedAt = $this->chainRootStartedAt($callerConversation);
        if ($chainRootStartedAt !== null && $chainRootStartedAt->diffInSeconds(now()) > config('llm-client.delegation.max_chain_seconds', 900)) {
            return ['error' => 'This delegation chain has been running too long and cannot delegate any further.'];
        }

        // 109-agent-as-capability (Phase 5/US3, data-model.md §7): the
        // agent-identity backstop -- refuses re-invoking $offeredAgent if
        // it is already active earlier in this SAME live chain, regardless
        // of whether every hop so far came from delegate_to_helper or a
        // capability offering, and regardless of how far under
        // max_chain_depth the chain currently is (identity-based, not
        // depth-based). The primary defense is the config-time union-graph
        // DFS (AgentHelperQuery::wouldOfferingCreateCycle()); this is the
        // runtime backstop for a data anomaly or race that bypasses it.
        $ancestorAgentIds = $this->ancestorAgentIds($callerConversation);
        if (in_array($fresh->offered_agent_id, $ancestorAgentIds, true)) {
            $cyclePath = $this->describeCyclePath($ancestorAgentIds, $callerConversation->agent_id, $offeredAgent);

            return ['error' => "This capability is already active earlier in this call chain and cannot be invoked again ({$cyclePath})."];
        }

        $delegation = $this->createDelegationRow(
            $callerConversation,
            $offeredAgent,
            $depth,
            $input,
            null,
            'in_progress',
            null,
            $enclosingDelegation?->managed_task_id,
            null,
            'capability_offering',
        );

        $helperConversation = Conversation::find($delegation->helper_conversation_id);

        // 109-agent-as-capability (Phase 6/US4, data-model.md §8,
        // research.md D4): a capability-agent call is bounded by its OWN,
        // independently-tunable capability_agent.max_iterations/max_seconds
        // -- never delegation.max_iterations/max_seconds, which bounds only
        // an ordinary delegate_to_helper hop. Passed through
        // runDelegatedTask()'s own $boundOptions override, mirroring
        // delegate()'s default-config-derived $delegationOptions shape
        // exactly (same two keys, same override mechanism, different
        // config source).
        $capabilityAgentOptions = [
            'max_iterations' => config('llm-client.capability_agent.max_iterations', 15),
            'deadline_at' => now()->addSeconds(config('llm-client.capability_agent.max_seconds', 180)),
        ];

        $sixFieldResult = $this->runDelegatedTask($delegation, $offeredAgent, $helperConversation, $capabilityAgentOptions);

        return $this->translateCapabilityResult($sixFieldResult);
    }

    /**
     * contracts/capability-agent-call.md "Result shapes": the six-field
     * delegation result, reduced to execute_operation's own plain shape --
     * byte-shape-identical to executeApiCall()'s own results, with no
     * status/helper/delegation_id/reason field leaking through on any
     * path (FR-005/FR-016/FR-017).
     *
     * 'reason' === 'bound_exceeded' (an exhausted/ceiling-reached
     * delegation) is checked FIRST, before the generic status === 'failure'
     * branch below -- runDelegatedTask() reports this case with
     * status: 'partial' (data-model.md §6's own "success/partial" grouping
     * describes a HELPER-reported partial success, output still present;
     * this is a distinct, System-detected non-completion with output
     * always null), so status alone cannot disambiguate it. Composed to
     * match the contract's own worked example verbatim: "Reached its time
     * limit before finishing. Partial: <content>".
     *
     * Every other status === 'failure' case (a thrown exception, the
     * helper's own self-reported failure, confirmation_required, or no
     * output at all) maps to {"error": $summary} directly. Anything else
     * (status success/partial with real output) returns that output raw,
     * unwrapped.
     */
    private function translateCapabilityResult(array $sixFieldResult): array
    {
        if (in_array($sixFieldResult['reason'] ?? null, ['bound_exceeded', 'task_budget'], true)) {
            $message = $sixFieldResult['undone'] ?? 'Reached its limit before finishing.';
            $partial = $sixFieldResult['summary'] ?? '';
            if ($partial !== '') {
                $message .= ' Partial: '.$partial;
            }

            return ['error' => $message];
        }

        if (($sixFieldResult['status'] ?? null) === 'failure') {
            return ['error' => $sixFieldResult['summary'] ?? 'The delegation failed due to an unexpected error.'];
        }

        return $sixFieldResult['output'] ?? [];
    }

    /**
     * The result an agent called as a capability gives its caller, from the
     * delegation's six-field result.
     *
     * @param array<string, mixed> $sixFieldResult
     * @return array<string, mixed>
     */
    public function capabilityResultFor(array $sixFieldResult): array
    {
        return $this->translateCapabilityResult($sixFieldResult);
    }

    /**
     * 101-parallel-subagent-execution (US1, contracts §1, research.md
     * D1/D3, tasks.md T019). $calls is the ordered list of one turn
     * iteration's delegate_to_helper tool calls, each
     * `{tool_call_id, helper_agent_id, task, context}`.
     *
     * Every call is validated up front via resolveAndValidate() -- a
     * refusal is recorded immediately, keyed by that call's own
     * tool_call_id, with no Delegation row and no job ever dispatched for
     * it. Every valid call gets its row created via the shared
     * createDelegationRow(), status 'queued', sharing one batch_id
     * generated once per invocation. Only once every valid row exists are
     * the jobs dispatched, so the per-batch ceiling is always evaluated
     * against the batch's true final size.
     *
     * @param array<int, array{tool_call_id: string, helper_agent_id: string, task: string, context: ?string, managed_task_id?: ?string, part_id?: ?string}> $calls
     *   103-manager-agent (Grounding note item 1): a call entry may
     *   optionally carry managed_task_id/part_id -- present for a call
     *   built from an assign_part tool call (AgentLoopService's own
     *   widened batch filter, research.md D2), absent (null) for an
     *   ordinary delegate_to_helper call, threaded through unchanged to
     *   createDelegationRow().
     * @return array<string, array<string, mixed>> keyed by, and in, the
     *   original $calls order (contracts §1's ordering guarantee) --
     *   regardless of which member actually finished first.
     */
    public function delegateBatch(Conversation $parentConversation, array $calls, ?string $taskBudgetId = null, ?\Closure $whileWaiting = null): array
    {
        $results = [];
        $validRows = [];
        $batchId = null;

        foreach ($calls as $call) {
            $toolCallId = $call['tool_call_id'];

            $resolved = $this->resolveAndValidate($parentConversation, $call['helper_agent_id']);
            if (isset($resolved['error'])) {
                $results[$toolCallId] = $resolved;
                continue;
            }

            if ($batchId === null) {
                $batchId = (string) Str::uuid();
            }

            // 103-manager-agent (T067): identical inheritance fallback as
            // delegate()'s own solo path -- an explicit managed_task_id on
            // the call entry (assign_part) always wins; otherwise inherit
            // via the same enclosing-delegation lookup resolveAndValidate()
            // already computed for this call above.
            $effectiveManagedTaskId = ($call['managed_task_id'] ?? null) ?? $resolved['inheritedManagedTaskId'];

            $validRows[$toolCallId] = $this->createDelegationRow(
                $parentConversation,
                $resolved['helperAgent'],
                $resolved['depth'],
                $call['task'],
                $call['context'] ?? null,
                'queued',
                $batchId,
                $effectiveManagedTaskId,
                $call['part_id'] ?? null,
                'delegate_to_helper',
                $taskBudgetId,
                $toolCallId,
            );
        }

        if (!empty($validRows)) {
            $queue = config('llm-client.delegation.concurrency.queue', 'delegation-batches');

            // Every valid row already exists BEFORE any job is dispatched
            // -- the per-batch/installation ceiling counts DelegationConcurrencyGate
            // evaluates are always against the batch's true final size.
            foreach ($validRows as $delegation) {
                RunDelegationBatchMemberJob::dispatch($delegation->id)->onQueue($queue);
            }

            $this->joinWait($validRows, $whileWaiting);

            foreach ($validRows as $toolCallId => $delegation) {
                $results[$toolCallId] = $this->sixFieldResultFromRow(Delegation::find($delegation->id));
            }
        }

        // Reassemble in the ORIGINAL $calls order regardless of the order
        // refusals/completions landed in $results above.
        $ordered = [];
        foreach ($calls as $call) {
            $ordered[$call['tool_call_id']] = $results[$call['tool_call_id']];
        }

        return $ordered;
    }

    /**
     * 101-parallel-subagent-execution (T018d): the public entry point
     * RunDelegationBatchMemberJob::handle() calls once DelegationConcurrencyGate
     * has admitted this member. The row and its helper Agent/Conversation
     * already exist by this point -- created up front by delegateBatch()
     * via the shared createDelegationRow() -- so this loads them back and
     * runs the exact same per-member execution path (runDelegatedTask())
     * a solo delegate() call already uses, guaranteeing identical
     * partial-failure handling and identical effort/spend accounting
     * (research.md D4/D5) between the batch and solo paths.
     */
    public function runBatchMember(Delegation $delegation): void
    {
        $helperAgent = $this->helperAgentOf($delegation);
        $helperConversation = Conversation::find($delegation->helper_conversation_id);

        $this->runDelegatedTask($delegation, $helperAgent, $helperConversation);
    }

    // -----------------------------------------------------------------
    // Resuming helpers after an interruption
    // -----------------------------------------------------------------

    /** The statuses a delegation never leaves. */
    private const TERMINAL_STATUSES = ['completed', 'exhausted', 'failed'];

    private function helperAgentOf(Delegation $delegation): ?Agent
    {
        return $this->agentQuery->findAgent($delegation->owner_user_id, $delegation->helper_agent_id)
            ?? Agent::withTrashed()->find($delegation->helper_agent_id);
    }

    /**
     * The bounds a delegation that is started from the top runs under: an
     * agent called as a capability has its own, every other hop the
     * delegation defaults.
     *
     * @return array<string, mixed>|null
     */
    private function boundOptionsFor(Delegation $delegation): ?array
    {
        if ($delegation->origin !== 'capability_offering') {
            return null;
        }

        return [
            'max_iterations' => config('llm-client.capability_agent.max_iterations', 15),
            'deadline_at' => now()->addSeconds(config('llm-client.capability_agent.max_seconds', 180)),
        ];
    }

    /**
     * The result of a delegation whose helper (or its worker) was interrupted,
     * for the task that is waiting on it (FR-017). A finished delegation
     * answers from its own row; otherwise the helper's run is resumed in
     * place, inline, with its deadline shifted by the time it sat, and the
     * delegation ends exactly as one that was never interrupted does. A
     * helper that never opened a run is started from the top: nothing it did
     * needs protecting. A helper still held by a live worker is waited for.
     *
     * @return array<string, mixed> the six-field result plus delegation_id/helper
     */
    public function resumeDelegation(Delegation $delegation, ?string $resumeDriver = null): array
    {
        $delegation = Delegation::find($delegation->id) ?? $delegation;
        if (in_array($delegation->status, self::TERMINAL_STATUSES, true)) {
            return $this->sixFieldResultFromRow($delegation);
        }

        $helperAgent = $this->helperAgentOf($delegation);
        $helperConversation = Conversation::find($delegation->helper_conversation_id);
        $runId = $this->helperRunIdFor($delegation->helper_conversation_id);

        if ($runId === null) {
            return $this->runDelegatedTask($delegation, $helperAgent, $helperConversation, $this->boundOptionsFor($delegation), $resumeDriver);
        }

        try {
            $rawResult = $this->resumeHelperRun($runId, null);
        } catch (\Throwable $e) {
            return $this->concludeFailedDelegation($delegation, $helperAgent, $helperConversation, $e);
        }

        if ($rawResult === null) {
            // A live worker holds the helper: it will conclude its own
            // delegation, and this task waits for that like any member.
            $this->joinWait([$delegation->id => $delegation]);

            return $this->sixFieldResultFromRow(Delegation::find($delegation->id));
        }

        return $this->concludeDelegation($delegation, $helperAgent, $helperConversation, $rawResult);
    }

    /**
     * A batch member whose worker died, resumed by the job its awaiting
     * owner dispatched for it: the helper's run is claimed on the job's
     * dispatch id and resumed in place, and the member's terminal row is
     * written as an uninterrupted member's is. A job whose claim is lost (the
     * member is being worked elsewhere) does nothing.
     */
    public function resumeBatchMember(Delegation $delegation, string $dispatchId): void
    {
        $helperAgent = $this->helperAgentOf($delegation);
        $helperConversation = Conversation::find($delegation->helper_conversation_id);
        $runId = $this->helperRunIdFor($delegation->helper_conversation_id);

        if ($runId === null) {
            $this->runDelegatedTask($delegation, $helperAgent, $helperConversation);

            return;
        }

        try {
            $rawResult = $this->resumeHelperRun($runId, $dispatchId);
        } catch (\Throwable $e) {
            $this->concludeFailedDelegation($delegation, $helperAgent, $helperConversation, $e);

            return;
        }

        if ($rawResult === null) {
            return;
        }

        $this->concludeDelegation($delegation, $helperAgent, $helperConversation, $rawResult);
    }

    /**
     * Resume one helper run through the resumer and hand back what the
     * helper's loop returned, as `run()` would have. A run already ended
     * (the worker died after the run closed and before the delegation was
     * written) answers from the run itself. Null when the run is held by a
     * live worker, or the claim was lost.
     *
     * @return array<string, mixed>|null
     */
    private function resumeHelperRun(string $runId, ?string $dispatchId): ?array
    {
        $row = DB::table('agent_runs')->where('id', $runId)->first();
        if ($row === null) {
            return null;
        }
        if ($row->end_state !== RunEndState::InProgress->value) {
            return $this->rawResultOfEndedRun($row);
        }

        if ($dispatchId === null) {
            // Only a run nobody is working may be taken: a sweep-marked one,
            // or one whose lease has run out.
            $idle = $row->resume_state === 'interrupted'
                || $row->lease_holder === null
                || ($row->lease_expires_at !== null && \Carbon\Carbon::parse($row->lease_expires_at)->lt(now()));
            if (!$idle) {
                return null;
            }

            $dispatchId = app(RunLease::class)->mintDispatch($runId, ['interrupted', 'working', 'resuming']);
            if ($dispatchId === null) {
                return null;
            }
        }

        $enclosingRunId = Context::get('run_id');
        $enclosingTaskBudgetId = Context::get('task_budget_id');
        try {
            $rawResult = app(RunResumer::class)->resume($runId, $dispatchId, ResumeCaller::Background);
        } finally {
            if ($enclosingRunId !== null) {
                Context::add('run_id', $enclosingRunId);
            }
            if ($enclosingTaskBudgetId !== null) {
                Context::add('task_budget_id', $enclosingTaskBudgetId);
            }
        }

        if ($rawResult !== null) {
            return $rawResult;
        }

        // The resumer may have closed the run itself (a cancelled helper).
        $after = DB::table('agent_runs')->where('id', $runId)->first();

        return $after !== null && $after->end_state !== RunEndState::InProgress->value
            ? $this->rawResultOfEndedRun($after)
            : null;
    }

    /**
     * What a helper's loop would have returned, rebuilt from its ended run
     * and the last thing it said.
     *
     * @return array<string, mixed>
     */
    private function rawResultOfEndedRun(object $run): array
    {
        $content = (string) (Conversation::find($run->conversation_id)?->messages()
            ->where('role', 'assistant')
            ->orderByDesc('created_at')
            ->value('content') ?? '');
        $reason = strtolower((string) ($run->end_reason ?? ''));

        if ($run->end_state === RunEndState::Completed->value) {
            $validated = json_decode($content, true);
            if (is_array($validated) && isset($validated['status'])) {
                return ['status' => 'completed', 'content' => $content, 'validated' => $validated];
            }

            return ['status' => 'error', 'content' => $content];
        }
        if (str_contains($reason, 'time bound')) {
            return ['status' => 'error', 'code' => 'time_ceiling_reached', 'content' => $content];
        }
        if (str_contains($reason, 'budget')) {
            return ['status' => 'error', 'code' => 'task_budget_reached', 'content' => $content];
        }

        return ['status' => 'stopped', 'code' => 'unresumable', 'content' => $content];
    }

    /**
     * A helper stopped by the resumer (its progress could not be continued
     * safely): the delegation it belongs to ends with a failure of its own
     * kind, so the task that delegated to it hears of the stop instead of
     * waiting for a result that will never come. Idempotent: a delegation
     * already ended is left alone.
     */
    public function recordHelperStopped(string $helperConversationId): void
    {
        $delegation = Delegation::where('helper_conversation_id', $helperConversationId)
            ->whereIn('status', ['queued', 'in_progress'])
            ->first();
        if ($delegation === null) {
            return;
        }

        $this->concludeDelegation(
            $delegation,
            $this->helperAgentOf($delegation),
            Conversation::find($helperConversationId),
            ['status' => 'stopped', 'code' => 'unresumable', 'content' => ''],
        );
    }

    /**
     * The resumed parent's batch path: its members' results by the call that
     * made each. Finished members are reused, queued ones started, a member
     * whose helper was interrupted resumed, and the rest waited for exactly
     * as the original join waits, with fresh deadlines.
     *
     * @param  iterable<Delegation>  $delegations
     * @return array<string, array<string, mixed>> keyed by `parent_tool_call_id`
     */
    public function rejoin(iterable $delegations, ?\Closure $whileWaiting = null): array
    {
        $pending = [];
        $all = [];
        foreach ($delegations as $delegation) {
            $delegation = Delegation::find($delegation->id) ?? $delegation;
            $all[] = $delegation;

            if (in_array($delegation->status, self::TERMINAL_STATUSES, true)) {
                continue;
            }

            if ($delegation->status === 'queued') {
                RunDelegationBatchMemberJob::dispatch($delegation->id)->onQueue(config('llm-client.delegation.concurrency.queue', 'delegation-batches'));
            } else {
                $this->resumeMemberIfInterrupted($delegation, true);
            }
            $pending[$delegation->id] = $delegation;
        }

        if (!empty($pending)) {
            $this->joinWait($pending, $whileWaiting);
        }

        $results = [];
        foreach ($all as $delegation) {
            $results[(string) $delegation->parent_tool_call_id] = $this->sixFieldResultFromRow(Delegation::find($delegation->id));
        }

        return $results;
    }

    /**
     * An `in_progress` batch member whose helper run lost its worker is
     * handed to a member job in resume mode; one that never opened a run
     * (its worker died right after admission) goes back to the queue. Both
     * are decided by one compare-and-set, so a poll that comes round again
     * does not dispatch twice. Returns whether it dispatched.
     *
     * @param bool $adoptMarked a member already marked interrupted (by the
     *   sweep, which counted that interruption) is taken at once: the caller
     *   is the one the sweep handed the member's recovery to
     */
    private function resumeMemberIfInterrupted(Delegation $delegation, bool $adoptMarked = false): bool
    {
        if ($delegation->batch_id === null || $delegation->status !== 'in_progress') {
            return false;
        }

        $queue = config('llm-client.delegation.concurrency.queue', 'delegation-batches');
        $run = DB::table('agent_runs')
            ->where('conversation_id', $delegation->helper_conversation_id)
            ->where('kind', RunKind::Interactive->value)
            ->orderBy('created_at')
            ->first(['id', 'end_state', 'resume_state', 'dispatch_id', 'lease_holder', 'lease_expires_at', 'interrupted_at', 'last_progress_at', 'consecutive_interruptions']);

        if ($run === null) {
            // Admitted but never started: only after the worker's own start-up
            // time has passed, back to the queue it came from.
            $grace = (int) config('llm-client.resume.helper_lease_seconds', 30) + (int) config('llm-client.resume.lease_grace_seconds', 30);
            if ($delegation->started_at === null || $delegation->started_at->gt(now()->subSeconds($grace))) {
                return false;
            }
            $requeued = Delegation::where('id', $delegation->id)->where('status', 'in_progress')->update(['status' => 'queued']);
            if ($requeued === 0) {
                return false;
            }
            RunDelegationBatchMemberJob::dispatch($delegation->id)->onQueue($queue);

            return true;
        }

        if ($run->end_state !== RunEndState::InProgress->value) {
            return false;
        }

        $window = (int) config('llm-client.resume.detection_window_seconds', 300);
        $state = (string) $run->resume_state;

        if ($adoptMarked && $state === 'interrupted') {
            $dispatch = app(RunLease::class)->mintDispatch((string) $run->id, ['interrupted']);
            if ($dispatch === null) {
                return false;
            }
            dispatch(RunDelegationBatchMemberJob::forResume($delegation->id, $dispatch))->onQueue($queue);

            return true;
        }

        $expired = match ($state) {
            'working', 'resuming' => $run->lease_expires_at !== null && \Carbon\Carbon::parse($run->lease_expires_at)->lt(now()),
            'interrupted' => $run->interrupted_at !== null && \Carbon\Carbon::parse($run->interrupted_at)->lt(now()->subSeconds($window)),
            default => false,
        };
        if (!$expired) {
            return false;
        }

        $dispatch = app(RunLease::class)->interruptExpired((string) $run->id, $run->dispatch_id !== null ? (string) $run->dispatch_id : null, $state);
        if ($dispatch === null) {
            return false;
        }

        app(ResumeEventLog::class)->record((string) $run->id, 'interruption_detected', null, (int) $run->consecutive_interruptions + 1, [
            'last_progress_at' => $run->last_progress_at !== null ? (string) $run->last_progress_at : null,
            'lease_expired_at' => $run->lease_expires_at !== null ? (string) $run->lease_expires_at : null,
            'resume_state_before' => $state,
            'detected_by' => 'join_wait',
        ]);

        dispatch(RunDelegationBatchMemberJob::forResume($delegation->id, $dispatch))->onQueue($queue);

        return true;
    }

    /**
     * 106-multi-agent-run-view (US2, research.md D4a -- the concrete
     * resolution of tasks.md T029's original open "implementation
     * detail"): the queued -> in_progress admission write itself lives in
     * DelegationConcurrencyGate::tryAdmit() (a plain query-builder update,
     * not a Delegation model save inside this class), so it cannot fire
     * this class's own private broadcast() calls the way every other
     * status write here does. RunDelegationBatchMemberJob::handle() calls
     * this method immediately after a successful tryAdmit() and before
     * runBatchMember(), so the admission transition still gets its
     * DelegationUpdated. Performs no read of admission state and makes no
     * assumption about WHY it is being called -- it cannot itself become a
     * second source of truth about whether admission actually happened.
     */
    public function broadcastDelegationAdmitted(string $delegationId): void
    {
        $this->broadcast(fn () => event(new DelegationUpdated($delegationId)));
    }

    /**
     * 101-parallel-subagent-execution (T017/contracts §5): the job's own
     * failed() hook -- fired when the queue worker kills the job for
     * exceeding its own $timeout, or when an exception escapes handle()
     * before runDelegatedTask()'s own try/catch ever gets a chance to
     * write a terminal row. No-op against a row that is already terminal
     * by some other path (runDelegatedTask() itself already finished, or
     * the parent's own join-wait deadline / the stale-batch sweep already
     * force-finalized it).
     */
    public function recordBatchMemberTimeoutOrFailure(string $delegationId, \Throwable $e): void
    {
        $delegation = Delegation::find($delegationId);
        if ($delegation === null || in_array($delegation->status, ['completed', 'exhausted', 'failed'], true)) {
            return;
        }

        $reason = str_contains(strtolower($e->getMessage()), 'timeout') || str_contains(strtolower(get_class($e)), 'timeout')
            ? 'timeout'
            : 'exception';

        $resultSummary = $reason === 'timeout'
            ? 'The delegation was terminated for exceeding its own time limit.'
            : 'The delegation failed due to an unexpected error.';
        $resultUndone = 'Everything -- the task could not be completed.';

        $delegation->status = 'failed';
        $delegation->completed_at = now();
        $delegation->outcome_summary = Str::limit($e->getMessage(), 500);
        $delegation->result_status = 'failure';
        $delegation->result_reason = $reason;
        $delegation->result_summary = $resultSummary;
        $delegation->result_output = null;
        $delegation->result_undone = $resultUndone;
        $delegation->result_truncated = false;
        $delegation->save();

        $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

        if ($delegation->parent_action_id !== null) {
            $sixFieldResult = [
                'status' => 'failure',
                'summary' => $resultSummary,
                'output' => null,
                'undone' => $resultUndone,
                'truncated' => false,
                'reason' => $reason,
            ];

            $this->runTraceRecorder->closeAction(
                $delegation->parent_action_id,
                ActionOutcome::Failure,
                Str::limit($e->getMessage(), 500),
                json_encode($sixFieldResult),
            );
        }
    }

    /**
     * 101-parallel-subagent-execution (research.md D4 layer 2, contracts
     * §1): force-finalizes a batch member that never reached a terminal
     * status within delegateBatch()'s own join-wait bound, or that
     * llm-client:resolve-stalled-delegations finds still stale.
     * Idempotent against a row that is already terminal by the time either
     * caller reaches it (the parent's own join-wait deadline check and the
     * sweep can both race to finalize the same row).
     */
    public function forceFinalizeBatchJoinTimeout(Delegation $delegation): void
    {
        if (in_array($delegation->status, ['completed', 'exhausted', 'failed'], true)) {
            return;
        }

        $resultSummary = 'The batch join-wait deadline passed before this member reached a terminal status.';
        $resultUndone = 'Everything -- the task could not be completed.';

        $delegation->status = 'exhausted';
        $delegation->completed_at = now();
        $delegation->outcome_summary = $resultSummary;
        $delegation->result_status = 'failure';
        $delegation->result_reason = 'batch_join_timeout';
        $delegation->result_summary = $resultSummary;
        $delegation->result_output = null;
        $delegation->result_undone = $resultUndone;
        $delegation->result_truncated = false;
        $delegation->save();

        $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

        if ($delegation->parent_action_id !== null) {
            $sixFieldResult = [
                'status' => 'failure',
                'summary' => $resultSummary,
                'output' => null,
                'undone' => $resultUndone,
                'truncated' => false,
                'reason' => 'batch_join_timeout',
            ];

            $this->runTraceRecorder->closeAction(
                $delegation->parent_action_id,
                ActionOutcome::Unfinished,
                null,
                json_encode($sixFieldResult),
            );
        }
    }

    /**
     * 110-delegation-deadlock-timeout (Phase 2, contracts/
     * delegation-chain-bounds.md §2): force-finalizes a delegation whose
     * chain has been detected as stalled -- either a solo delegation whose
     * owning process died (the generalized sweep, D3) or another future
     * caller with its own reason to give up on a chain. Mirrors
     * forceFinalizeBatchJoinTimeout()'s exact shape (terminal-status guard,
     * status = 'exhausted', broadcast, run-trace action close); the one
     * difference is $reason, which becomes result_reason directly instead
     * of the hardcoded 'batch_join_timeout'.
     *
     * 110-delegation-deadlock-timeout (Phase 5, tasks.md T035, research.md
     * D4, data-model.md "Stop Record"): result_summary/outcome_summary name
     * both participants (Phase 6, T040) AND carry the delegation's own
     * helper conversation's last persisted assistant Message when there is
     * one -- read exactly as runDelegatedTask()'s own $exhaustionReasons
     * branch reads it (same
     * `->messages()->where('role', 'assistant')->orderByDesc('created_at')
     * ->value('content')` query, same `Str::limit(..., 500)` cap) -- so
     * whatever partial, useful work the helper had already produced before
     * its owning process died is preserved in what is reported back
     * (FR-006) without costing the account of what was waiting on what
     * (FR-008/US4 AC2). That content already lives in the database by the
     * time the sweep runs; nothing about the dead process needs to still be
     * alive to report it.
     *
     * Idempotent against a row that is already terminal by the time the
     * caller reaches it, exactly like forceFinalizeBatchJoinTimeout().
     */
    public function forceFinalizeStalledDelegation(Delegation $delegation, string $reason = 'chain_stalled'): void
    {
        if (in_array($delegation->status, ['completed', 'exhausted', 'failed'], true)) {
            return;
        }

        $helperConversation = Conversation::find($delegation->helper_conversation_id);

        $partialResult = $helperConversation !== null
            ? (string) ($helperConversation->messages()
                ->where('role', 'assistant')
                ->orderByDesc('created_at')
                ->value('content') ?? '')
            : '';

        // 110-delegation-deadlock-timeout (Phase 6/US4, tasks.md T040b,
        // spec.md User Story 4 AC2): when there is no partial assistant
        // content to fall back on, the placeholder itself now names both
        // participants -- the helper agent that was running, and the
        // parent agent it was working for -- rather than a generic
        // message naming neither. withTrashed() mirrors runBatchMember()'s
        // own lookup: an agent deactivated/deleted between the delegation
        // starting and the sweep finding it stalled must still be
        // nameable in the report. Falls back to the raw id (never null)
        // if even a withTrashed() lookup misses, mirroring
        // resolveAndValidate()'s own `$helperAgent?->name ?? $helperAgentId`
        // precedent.
        $helperAgentName = Agent::withTrashed()->find($delegation->helper_agent_id)?->name ?? $delegation->helper_agent_id;
        $parentAgentName = Agent::withTrashed()->find($delegation->parent_agent_id)?->name ?? $delegation->parent_agent_id;

        // 110-delegation-deadlock-timeout (reconciliation of Phase 5's
        // T035 against Phase 6's T040, data-model.md "Stop Record"): the
        // participant account and the preserved partial output are NOT
        // alternatives -- data-model.md composes a Stop Record from "the
        // helper agent's name, the parent agent's name, the reason, and --
        // when the finalized row's own last-known helper conversation
        // content is non-empty -- the partial output already produced".
        // Composing them as an either/or (T035's partial-only summary,
        // T040's names-only placeholder) satisfied FR-006 and US4 AC2 only
        // in mutually exclusive branches: a stop that HAD preserved partial
        // work named no participants at all, which is precisely the case
        // US4 AC2 asks the account for. The account is stated first so it
        // survives any downstream truncation, with the partial content
        // appended under the same "Partial: " label
        // translateCapabilityResult() already uses for a bound-exceeded
        // helper's own partial output.
        $stopAccount = "The delegation from \"{$parentAgentName}\" to \"{$helperAgentName}\" was force-finalized as stalled.";

        $resultSummary = $partialResult !== ''
            ? $stopAccount.' Partial: '.Str::limit($partialResult, 500)
            : $stopAccount;
        $resultUndone = 'Everything -- the task could not be completed.';

        $delegation->status = 'exhausted';
        $delegation->completed_at = now();
        $delegation->outcome_summary = $resultSummary;
        $delegation->result_status = 'failure';
        $delegation->result_reason = $reason;
        $delegation->result_summary = $resultSummary;
        $delegation->result_output = null;
        $delegation->result_undone = $resultUndone;
        $delegation->result_truncated = false;
        $delegation->save();

        $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

        if ($delegation->parent_action_id !== null) {
            $sixFieldResult = [
                'status' => 'failure',
                'summary' => $resultSummary,
                'output' => null,
                'undone' => $resultUndone,
                'truncated' => false,
                'reason' => $reason,
            ];

            $this->runTraceRecorder->closeAction(
                $delegation->parent_action_id,
                ActionOutcome::Unfinished,
                null,
                json_encode($sixFieldResult),
            );
        }
    }

    /**
     * 110-delegation-deadlock-timeout (Phase 5/US3, tasks.md T034,
     * research.md D3, contracts/delegation-chain-bounds.md §2
     * "Whole-subtree finalization (new)"): the entry point
     * ResolveStalledDelegationsCommand's solo-delegation branch calls for
     * each row its own flat stale+idle query directly matches (the
     * "trigger" row) -- finalizes that row via forceFinalizeStalledDelegation()
     * and then walks the trigger row's OWN parent_conversation_id chain
     * backward, the identical `Delegation::where('helper_conversation_id',
     * ...)->first()` traversal ancestorAgentIds() already performs (same
     * loop shape, same visited-conversation-id guard against a data-level
     * cycle), finalizing every ancestor Delegation row found along the way
     * that is STILL 'in_progress'.
     *
     * Deliberately does NOT re-check staleness/idleness on an ancestor: a
     * dead process leaves every Delegation row from the point of failure up
     * to the chain's root simultaneously 'in_progress' (they were all
     * synchronously blocked waiting on each other inside the SAME OS
     * process), so an ancestor whose own row happens to look "recently
     * active" in isolation (its helper run produced a run-trace action
     * shortly before the process died) is still just as stuck as the
     * trigger row that proved the process is gone -- only the trigger row
     * itself, found by the sweep's own flat query, is required to pass the
     * ordinary stale+idle eligibility check (data-model.md "Validation
     * rules"). A row already terminal by the time the walk reaches it (won
     * a race against an earlier sweep run, or completed normally moments
     * before its process died) is left untouched, both by this method's own
     * explicit status check below and by forceFinalizeStalledDelegation()'s
     * own internal terminal-status guard -- the walk still continues past
     * it toward the root regardless, since a terminal ancestor does not
     * prove anything about whether ITS OWN parent is also stuck.
     */
    public function finalizeStalledChain(Delegation $delegation): void
    {
        $this->forceFinalizeStalledDelegation($delegation);

        $visitedConversationIds = [];
        $currentConversationId = $delegation->parent_conversation_id;

        while (true) {
            if (isset($visitedConversationIds[$currentConversationId])) {
                break;
            }
            $visitedConversationIds[$currentConversationId] = true;

            $ancestor = Delegation::where('helper_conversation_id', $currentConversationId)->first();
            if ($ancestor === null) {
                break;
            }

            if ($ancestor->status === 'in_progress') {
                $this->forceFinalizeStalledDelegation($ancestor);
            }

            $currentConversationId = $ancestor->parent_conversation_id;
        }
    }

    /**
     * 101-parallel-subagent-execution (T018a): the refusal checks +
     * depth computation shared by delegate() and delegateBatch() -- the
     * original delegate()'s own L52-99, unchanged in behavior.
     *
     * 103-manager-agent (T067, Grounding note item 2): also resolves
     * inheritedManagedTaskId -- the SAME enclosing-delegation lookup used
     * for depth, immediately below -- so managed_task_id propagates
     * exactly the way depth already does, with no second, independently-
     * maintained lookup.
     *
     * @return array{error: string, message: string}|array{helperAgent: Agent, depth: int, inheritedManagedTaskId: ?string}
     */
    private function resolveAndValidate(Conversation $parentConversation, string $helperAgentId): array
    {
        if ($parentConversation->agent_id === null) {
            return [
                'error' => 'no_bound_agent',
                'message' => 'This conversation is not bound to an agent, so it has no assigned helpers to delegate to.',
            ];
        }

        $currentAgentId = $parentConversation->agent_id;
        $ownerUserId = (string) $parentConversation->user_id;

        // D8: only an already-assigned, still-active helper may receive a
        // delegation -- the assignment surviving the helper's own
        // deactivation is not enough on its own.
        $hasActiveAssignment = AgentHelperAssignment::where('parent_agent_id', $currentAgentId)
            ->where('helper_agent_id', $helperAgentId)
            ->whereNull('deleted_at')
            ->exists();

        $helperAgent = $hasActiveAssignment ? $this->agentQuery->findAgent($ownerUserId, $helperAgentId) : null;

        if (!$hasActiveAssignment || $helperAgent === null || $helperAgent->is_active === false) {
            $name = $helperAgent?->name ?? $helperAgentId;

            return [
                'error' => 'not_an_assigned_helper',
                'message' => "\"{$name}\" is not one of your assigned helpers.",
            ];
        }

        // D4: depth, computed and enforced. Ordered by started_at, never a
        // bare latest(): agent_delegations has no created_at column (the
        // model is $timestamps = false with its own started_at/completed_at,
        // data-model.md §1), and Eloquent's argument-less latest() would
        // emit `order by created_at desc` -- silently tolerated by SQLite
        // (an unresolvable double-quoted identifier degrades to a string
        // literal) but a hard "Unknown column in 'order clause'" error on
        // MySQL/MariaDB, i.e. on every real delegation in production.
        $enclosingDelegation = Delegation::where('helper_conversation_id', $parentConversation->id)
            ->latest('started_at')
            ->first();
        $depth = $enclosingDelegation !== null ? $enclosingDelegation->depth + 1 : 1;

        if ($depth > config('llm-client.delegation.max_chain_depth', 5)) {
            return [
                'error' => 'delegation_depth_exceeded',
                'message' => 'This delegation chain has reached its maximum depth and cannot delegate any further.',
            ];
        }

        // 110-delegation-deadlock-timeout (Phase 4/US2, research.md D1,
        // contracts/delegation-chain-bounds.md §1): the cumulative
        // chain-wide elapsed-time bound -- checked AFTER depth (the
        // cheaper, O(1) check) but BEFORE the O(depth) identity-cycle
        // backstop below (data-model.md "Validation rules"). Refuses
        // before a new Delegation row is ever written, identical to the
        // depth refusal's own all-or-nothing contract.
        $chainRootStartedAt = $this->chainRootStartedAt($parentConversation);
        if ($chainRootStartedAt !== null && $chainRootStartedAt->diffInSeconds(now()) > config('llm-client.delegation.max_chain_seconds', 900)) {
            return [
                'error' => 'delegation_chain_time_exceeded',
                'message' => 'This delegation chain has been running too long and cannot delegate any further.',
            ];
        }

        // 109-agent-as-capability (Phase 5/US3, data-model.md §7): the
        // agent-identity backstop -- a NEW, full ancestor walk (distinct
        // from the single-hop enclosing-delegation lookup above, which
        // only computes depth), collecting every parent_agent_id seen
        // while walking helper_conversation_id backward from
        // $parentConversation. If $helperAgentId is already active
        // earlier in this SAME live chain, the call is refused with its
        // own distinct error code -- never delegation_depth_exceeded,
        // even when (as here) the chain's own depth is well under the
        // configured ceiling (identity-based, not depth-based). Mirrors
        // EffectiveBoundResolver::check()'s own identical backstop for
        // the permission-bound walk.
        $ancestorAgentIds = $this->ancestorAgentIds($parentConversation);
        if (in_array($helperAgentId, $ancestorAgentIds, true)) {
            $cyclePath = $this->describeCyclePath($ancestorAgentIds, $currentAgentId, $helperAgent);

            return [
                'error' => 'agent_already_active_in_chain',
                'message' => "\"{$helperAgent->name}\" is already active earlier in this delegation chain and cannot be invoked again ({$cyclePath}).",
            ];
        }

        return [
            'helperAgent' => $helperAgent,
            'depth' => $depth,
            'inheritedManagedTaskId' => $enclosingDelegation?->managed_task_id,
        ];
    }

    /**
     * The conversation at the root of the delegation chain $conversationId
     * belongs to: the same backward walk as chainRootStartedAt() (helper
     * conversation -> its delegation row -> the caller's conversation,
     * guarded against a data-level cycle), returning the last conversation
     * reached. A conversation that is no one's helper is its own root.
     *
     * Static and query-only, so callers that only need the root never
     * construct this service.
     */
    public static function chainRootConversationId(string $conversationId): string
    {
        $visitedConversationIds = [];
        $currentConversationId = $conversationId;

        while (true) {
            if (isset($visitedConversationIds[$currentConversationId])) {
                break;
            }
            $visitedConversationIds[$currentConversationId] = true;

            $delegation = Delegation::where('helper_conversation_id', $currentConversationId)
                ->latest('started_at')
                ->first();
            if ($delegation === null || $delegation->parent_conversation_id === null) {
                break;
            }

            $currentConversationId = (string) $delegation->parent_conversation_id;
        }

        return $currentConversationId;
    }

    /**
     * 110-delegation-deadlock-timeout (Phase 2, research.md D1,
     * data-model.md "Chain root start time"): mirrors ancestorAgentIds()'s
     * own backward walk exactly in structure (same `while (true)` loop,
     * same visited-conversation-id guard against a data-level cycle, same
     * `Delegation::where('helper_conversation_id', ...)` lookup pattern) --
     * but tracks and returns the EARLIEST started_at seen across the walk
     * (the last delegation row found before the walk terminates, since the
     * walk goes from $conversation backward toward the chain's root)
     * instead of collecting agent ids. Ordered explicitly by started_at,
     * never a bare latest() (see resolveAndValidate()'s own comment on
     * why -- agent_delegations has no created_at column).
     *
     * Returns null when $conversation is not part of any chain at all (no
     * Delegation row anywhere names it as a helper).
     */
    private function chainRootStartedAt(Conversation $conversation): ?\Carbon\Carbon
    {
        $rootStartedAt = null;
        $visitedConversationIds = [];
        $currentConversationId = $conversation->id;

        while (true) {
            if (isset($visitedConversationIds[$currentConversationId])) {
                break;
            }
            $visitedConversationIds[$currentConversationId] = true;

            $delegation = Delegation::where('helper_conversation_id', $currentConversationId)
                ->latest('started_at')
                ->first();
            if ($delegation === null) {
                break;
            }

            $rootStartedAt = $delegation->started_at;
            $currentConversationId = $delegation->parent_conversation_id;
        }

        return $rootStartedAt;
    }

    /**
     * 109-agent-as-capability (Phase 5/US3, data-model.md §7, Grounding
     * note 8): the full ancestor-AGENT-id walk shared by
     * resolveAndValidate() (delegate()'s own eligibility path) and
     * invokeAsCapability() -- analogous to EffectiveBoundResolver::
     * check()'s own `while (true)` loop, but collecting agent ids rather
     * than evaluating permission bounds. Genuinely new code, not an
     * extension of resolveAndValidate()'s own single-hop enclosing-
     * delegation lookup (which only ever looks at ONE row, for depth).
     * Bounded by the same conversation-id visited-set guard
     * EffectiveBoundResolver::check() uses, against a data-level cycle in
     * agent_delegations.
     *
     * Read (not modified) by 110-delegation-deadlock-timeout's new
     * chain-time-bound check, which reuses this same backward-walk
     * pattern in a sibling method (chainRootStartedAt()).
     *
     * @return list<string>
     */
    private function ancestorAgentIds(Conversation $conversation): array
    {
        $agentIds = [];
        $visitedConversationIds = [];
        $currentConversationId = $conversation->id;

        while (true) {
            if (isset($visitedConversationIds[$currentConversationId])) {
                break;
            }
            $visitedConversationIds[$currentConversationId] = true;

            $delegation = Delegation::where('helper_conversation_id', $currentConversationId)->first();
            if ($delegation === null) {
                break;
            }

            $agentIds[] = $delegation->parent_agent_id;
            $currentConversationId = $delegation->parent_conversation_id;
        }

        return $agentIds;
    }

    /**
     * 110-delegation-deadlock-timeout (Phase 6/US4, tasks.md T040a,
     * research.md D4, spec.md User Story 4 AC1): renders the full cycle
     * path for the `agent_already_active_in_chain` refusal message --
     * shared by resolveAndValidate()'s and invokeAsCapability()'s own
     * identical identity-cycle backstops, so the two never drift apart.
     *
     * $ancestorAgentIds is ancestorAgentIds()'s own innermost-to-outermost
     * order (closest ancestor first, chain root last); reversed here to
     * read root-first, then the current (attempting) agent appended, then
     * the already-active agent's own name pushed on last -- so the
     * rendered path reads as "the order the loop would have formed"
     * (US4 AC1), e.g. "A -> B -> C -> A" for an indirect A->B->C->A cycle
     * refused at C's attempt to re-invoke A.
     */
    private function describeCyclePath(array $ancestorAgentIds, string $currentAgentId, Agent $reInvokedAgent): string
    {
        $pathAgentIds = array_reverse($ancestorAgentIds);
        $pathAgentIds[] = $currentAgentId;

        $names = Agent::whereIn('id', array_unique($pathAgentIds))->pluck('name', 'id');

        $pathNames = array_map(fn ($id) => $names[$id] ?? $id, $pathAgentIds);
        $pathNames[] = $reInvokedAgent->name;

        return implode(' -> ', $pathNames);
    }

    /**
     * 101-parallel-subagent-execution (T018b): the ephemeral helper
     * Conversation creation, the Delegation row creation, and the
     * ActionType::Delegation action open -- the original delegate()'s own
     * L101-145, now the ONE shared write path for row+action creation so
     * delegate()/delegateBatch() cannot silently drift apart.
     * Parameterized on $status/$batchId: delegate() calls this with
     * status: 'in_progress'/batchId: null (its own existing behavior,
     * unchanged); delegateBatch() calls it with status: 'queued'/batchId:
     * the batch's own freshly-generated id.
     *
     * $origin (109-agent-as-capability, data-model.md §6, Grounding note
     * 9): defaults to 'delegate_to_helper' for every pre-existing call
     * site, unchanged; only invokeAsCapability() passes
     * 'capability_offering'. Read-only, audit/reconstruction purpose only
     * (FR-020) -- no runtime branch anywhere else reads this column except
     * composeDelegationDisclosure()'s own deliberate exclusion below, which
     * must never announce a capability-agent call back to the calling
     * agent (FR-003).
     */
    private function createDelegationRow(
        Conversation $parentConversation,
        Agent $helperAgent,
        int $depth,
        string $task,
        ?string $context,
        string $status,
        ?string $batchId,
        ?string $managedTaskId = null,
        ?string $partId = null,
        string $origin = 'delegate_to_helper',
        ?string $taskBudgetId = null,
        ?string $parentToolCallId = null,
    ): Delegation {
        $ownerUserId = (string) $parentConversation->user_id;

        // D1: a brand-new, isolated ephemeral conversation for this one
        // delegation -- the exact server/model resolution recipe
        // ConversationController::store() already uses for any other
        // agent-bound conversation.
        $resolution = app(RoleResolver::class)->resolve(ModelRole::Inference, $ownerUserId);
        $serverId = $resolution->hasEffectiveModel() ? $resolution->server->id : null;
        $modelName = $resolution->hasEffectiveModel() ? $resolution->model : null;

        $helperConversation = Conversation::create([
            'user_id' => $ownerUserId,
            'server_id' => $serverId,
            'model' => $modelName,
            'character' => 'Clarion',
            'channel' => 'agent-delegation',
            'agent_id' => $helperAgent->id,
            'agent_version_id' => $helperAgent->current_version_id,
            'active_task_budget_id' => $taskBudgetId ?? $parentConversation->active_task_budget_id,
        ]);

        $parentRunId = Context::get('run_id');

        $delegation = Delegation::create([
            'parent_conversation_id' => $parentConversation->id,
            'parent_agent_id' => $parentConversation->agent_id,
            'helper_agent_id' => $helperAgent->id,
            'helper_conversation_id' => $helperConversation->id,
            'helper_agent_version_id' => $helperAgent->current_version_id,
            'owner_user_id' => $ownerUserId,
            'task' => $task,
            'context' => $context,
            'depth' => $depth,
            'status' => $status,
            'batch_id' => $batchId,
            'parent_run_id' => $parentRunId,
            'started_at' => now(),
            // 103-manager-agent (Grounding note item 1): null for every
            // pre-existing call site (delegate()/delegateBatch()'s own
            // ordinary delegate_to_helper path) -- only ManagerService's
            // assign_part handling ever passes non-null here.
            'managed_task_id' => $managedTaskId,
            'part_id' => $partId,
            'origin' => $origin,
            'parent_tool_call_id' => $this->parentToolCallIdOf($parentToolCallId),
        ]);

        app(\ClarionApp\LlmClient\Contracts\FaultInjector::class)->reach('after_delegation_row');

        $actionId = $this->runTraceRecorder->openAction(
            $this->currentOpenStepId($parentRunId),
            ActionType::Delegation,
            $helperAgent->name,
            null,
            null,
            $delegation->parent_tool_call_id,
        );

        if ($actionId !== null) {
            $delegation->parent_action_id = $actionId;
            $delegation->save();
        }

        // Row creation -- 'queued' for a batch member, 'in_progress' for a
        // solo delegation (research.md D4) -- fired once here regardless of
        // whether the conditional parent_action_id save above ran.
        $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

        return $delegation;
    }

    /**
     * The provider's call id this delegation was created from: the explicit
     * id a batch member passes (one ambient value cannot serve a batch),
     * else the ambient tool-call id the funnel stamped, cut to the column
     * width. Null when created outside a tool call.
     */
    private function parentToolCallIdOf(?string $explicit): ?string
    {
        $id = $explicit ?? Context::get('tool_call_id');
        if ($id === null) {
            return null;
        }

        return mb_substr((string) $id, 0, 255);
    }

    /**
     * 101-parallel-subagent-execution (T018c): composing the seed
     * message, the try/catch/finally around the nested run() call, and
     * every outcome-to-Delegation-column/six-field-result mapping -- the
     * original delegate()'s own L147-467, unchanged in behavior, now
     * called by delegate() for the solo path exactly as before and by
     * runBatchMember() for a concurrent batch member.
     *
     * @return array<string, mixed>
     */
    private function runDelegatedTask(Delegation $delegation, Agent $helperAgent, Conversation $helperConversation, ?array $boundOptions = null, ?string $resumeDriver = null): array
    {
        $actionId = $delegation->parent_action_id;

        $composedMessage = $this->composeSeedMessage($delegation->task, $delegation->context);

        // D6: the parent's own ambient run id must survive the nested
        // run() call below -- openRun()/closeRun() (inside the helper's
        // own run()) overwrite, then unconditionally clear, the ambient
        // Context slot with no awareness of nesting.
        $enclosingRunId = Context::get('run_id');
        $enclosingTaskBudgetId = Context::get('task_budget_id');

        // D3: the delegation-specific bounds -- an $options override on the
        // nested run() call only, never mutating the shared config the
        // parent's own outer loop reads. 109-agent-as-capability (Phase 6/
        // US4, research.md D4): $boundOptions lets a caller other than a
        // plain delegate_to_helper hop (i.e. invokeAsCapability()) supply
        // its own max_iterations/deadline_at pair -- derived from
        // capability_agent.* rather than delegation.* -- through the exact
        // same override mechanism, so the two entry points' bounds can
        // differ without either mutating the other's config reads.
        // 134-resumable-long-tasks: the helper's own run is driven by its
        // delegator. The row tells the common two (a batch member has a
        // batch_id; everything else is a plain solo hop resumed by its
        // parent); a sequence stage or a consensus contributor goes
        // through the same solo write path, so those two pass their own
        // driver explicitly.
        $driver = $resumeDriver ?? ($delegation->batch_id !== null ? ResumeDriver::BatchMember->value : ResumeDriver::Parent->value);

        $delegationOptions = array_merge([
            'max_iterations' => config('llm-client.delegation.max_iterations', 10),
            'deadline_at' => now()->addSeconds(config('llm-client.delegation.max_seconds', 120)),
            // 099-result-aggregation (research.md D1): every delegated
            // helper's final answer is schema-validated against the
            // mandatory delegation_result shape, with its own retry ceiling
            // distinct from the delegation's own iteration/time bounds.
            'preset' => 'delegation_result',
            'retry_on_validation_failure' => true,
            'max_schema_retries' => config('llm-client.delegation.max_result_schema_retries', 2),
            '_resume_driver' => $driver,
        ], $boundOptions ?? []);

        try {
            $rawResult = $this->agentLoopService->run($helperConversation, $composedMessage, $delegationOptions);
        } catch (\Throwable $e) {
            return $this->concludeFailedDelegation($delegation, $helperAgent, $helperConversation, $e);
        } finally {
            if ($enclosingRunId !== null) {
                Context::add('run_id', $enclosingRunId);
            }
            if ($enclosingTaskBudgetId !== null) {
                Context::add('task_budget_id', $enclosingTaskBudgetId);
            }
        }

        return $this->concludeDelegation($delegation, $helperAgent, $helperConversation, $rawResult);
    }

    /**
     * The terminal write for a delegation whose helper run threw (or whose
     * resumed run threw): a late result is discarded, otherwise the row is
     * mapped to a terminal `failed` outcome, exactly as an uninterrupted
     * delegation maps it.
     *
     * @return array<string, mixed>
     */
    private function concludeFailedDelegation(Delegation $delegation, Agent $helperAgent, Conversation $helperConversation, \Throwable $e): array
    {
        $actionId = $delegation->parent_action_id;

        // 110-delegation-deadlock-timeout (FR-013): if the chain was
        // stopped while this hop was still running, the outcome this
        // hop is about to report is a LATE result and must be
        // discarded rather than written over the already-resolved row.
        $lateResult = $this->discardedLateResult($delegation);
        if ($lateResult !== null) {
            return $lateResult;
        }

        // D5: a thrown exception from the nested run() call must never
        // propagate to the parent's own loop -- caught here and mapped
        // to a terminal 'failed' Delegation, matching the ordinary
        // ceiling/completion outcomes' own shape (FR-008/FR-012).
        $failureReason = Str::limit($e->getMessage(), 500);

        $delegation->status = 'failed';
        $delegation->completed_at = now();
        $delegation->outcome_summary = $failureReason;
        // A helper run that opened and then threw still has its own,
        // fully-traced (Failed-closed) run row -- linking it here keeps
        // FR-012 recoverability true of a failed delegation too, not
        // just a completed one (data-model.md §1: helper_run_id is
        // "null only if run tracing is disabled").
        $delegation->helper_run_id = $this->helperRunIdFor($helperConversation->id);

        // 099-result-aggregation (research.md D2, checked FIRST, before
        // the generic \Throwable handling below): a SchemaValidationError
        // means the helper's own final answer either never conformed to
        // the mandatory delegation_result schema, or was empty --
        // getRawContent() is the only field that distinguishes the two
        // (User Story 5 AC1 vs AC2).
        if ($e instanceof SchemaValidationError) {
            $resultReason = trim($e->getRawContent()) === '' ? 'no_output' : 'malformed_output';
            $resultSummary = $resultReason === 'no_output'
                ? 'The helper produced no output at all.'
                : "The helper's output did not conform to the required result schema.";
        } else {
            $resultReason = 'exception';
            $resultSummary = 'The delegation failed due to an unexpected error.';
        }

        // FR-007: a failure never carries content that could be mistaken
        // for genuine output -- no content was ever produced on either
        // of these paths, so result_output stays null.
        $resultUndone = 'Everything -- the task could not be completed.';

        $delegation->result_status = 'failure';
        $delegation->result_reason = $resultReason;
        $delegation->result_summary = $resultSummary;
        $delegation->result_output = null;
        $delegation->result_undone = $resultUndone;
        $delegation->result_truncated = false;
        $delegation->save();

        $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

        $sixFieldResult = [
            'status' => 'failure',
            'summary' => $resultSummary,
            'output' => null,
            'undone' => $resultUndone,
            'truncated' => false,
            'reason' => $resultReason,
        ];

        $this->closeDelegationAction($actionId, ActionOutcome::Failure, $failureReason, json_encode($sixFieldResult));

        return array_merge(
            ['delegation_id' => $delegation->id, 'helper' => $helperAgent->name],
            $sixFieldResult,
        );
    }

    /**
     * Everything a delegation does once its helper run has returned: the late-
     * result guard, then the terminal write that maps the run's outcome to the
     * delegation row, the parent's trace action and the six-field result. Shared
     * by a delegation that ran straight through and one whose helper run was
     * resumed after an interruption, so both end exactly the same way.
     *
     * @param array<string, mixed> $rawResult what the helper's loop returned
     * @return array<string, mixed>
     */
    private function concludeDelegation(Delegation $delegation, Agent $helperAgent, Conversation $helperConversation, array $rawResult): array
    {
        $actionId = $delegation->parent_action_id;

        // The helper's run was taken over by another worker while this one
        // was slow (a waiting parent re-drove the member): the delegation
        // is that worker's to conclude. This one writes nothing and stops.
        if (($rawResult['status'] ?? null) === 'superseded') {
            return ['delegation_id' => $delegation->id, 'helper' => $helperAgent->name, 'status' => 'superseded'];
        }

        // 110-delegation-deadlock-timeout (FR-013): the same late-result
        // check the catch branch above applies, covering every one of the
        // terminal writes below (completed / bound-exceeded / confirmation
        // required / no-output) in one place, since all four are reached
        // only through this single point after the nested run() returns.
        $lateResult = $this->discardedLateResult($delegation);
        if ($lateResult !== null) {
            return $lateResult;
        }

        $content = $rawResult['content'] ?? '';
        $delegation->helper_run_id = $this->helperRunIdFor($helperConversation->id);

        // D3: a ceiling-reached return from the nested run() maps to a
        // terminal 'exhausted' Delegation.status -- distinct from a
        // genuine failure (Phase 6), never Failure on the trace row.
        $exhaustionReasons = [
            'max_iterations' => 'iteration_limit',
            'time_ceiling_reached' => 'time_limit',
            'task_budget_reached' => 'task_budget',
        ];
        $code = $rawResult['code'] ?? null;

        if (($rawResult['status'] ?? null) === 'completed') {
            // 099-result-aggregation (data-model.md §3, research.md D3): the
            // schema-validated result -- not the raw content string -- is
            // the source of truth for every result_* column and for the
            // revised delegate_to_helper tool-result shape.
            $validated = $rawResult['validated'] ?? [];
            $validatedStatus = $validated['status'] ?? null;

            $reasonForStatus = [
                'success' => null,
                'partial' => 'helper_reported',
                'failure' => 'helper_reported',
            ];

            $resultStatus = $validatedStatus;
            $resultReason = $reasonForStatus[$validatedStatus] ?? null;
            $resultSummary = $validated['summary'] ?? null;
            $resultUndone = $validated['undone'] ?? '';

            if ($resultStatus === 'failure') {
                // FR-007: a failure never carries content that could be
                // mistaken for genuine output, regardless of whatever the
                // helper's own output object contained.
                $resultOutput = null;
                $resultTruncated = false;
                $decodedOutput = null;
            } else {
                $resultOutput = $this->contentSanitizer->truncate(
                    json_encode($validated['output'] ?? []),
                    config('llm-client.delegation.result_output_cap_bytes', 8192),
                );
                $resultTruncated = $this->contentSanitizer->isTruncated($resultOutput);

                // 099-result-aggregation Phase 7 gap fix (tasks.md T048,
                // contracts §2's invariant): the tool-result's own `output`
                // key must come from the PRE-truncation validated array,
                // never from json_decode()-ing the (possibly truncated)
                // stored string -- truncation can cut mid-JSON-object, and
                // json_decode() on a cut string silently returns null,
                // which would make a truncated success/partial result's
                // `output` indistinguishable from a genuine failure's
                // `output: null`. The DB column ($resultOutput, above)
                // stays truncated exactly as before; only the in-memory
                // tool-result's `output` changes source.
                $decodedOutput = $validated['output'] ?? [];
            }

            $delegation->status = 'completed';
            $delegation->completed_at = now();
            $delegation->outcome_summary = Str::limit((string) $content, 500);
            $delegation->result_status = $resultStatus;
            $delegation->result_reason = $resultReason;
            $delegation->result_summary = $resultSummary;
            $delegation->result_output = $resultOutput;
            $delegation->result_undone = $resultUndone;
            $delegation->result_truncated = $resultTruncated;
            $delegation->save();

            $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

            $sixFieldResult = [
                'status' => $resultStatus,
                'summary' => $resultSummary,
                'output' => $decodedOutput,
                'undone' => $resultUndone,
                'truncated' => $resultTruncated,
                'reason' => $resultReason,
            ];

            $this->closeDelegationAction($actionId, ActionOutcome::Success, null, json_encode($sixFieldResult));

            return array_merge(
                ['delegation_id' => $delegation->id, 'helper' => $helperAgent->name],
                $sixFieldResult,
            );
        }

        if ($code !== null && array_key_exists($code, $exhaustionReasons)) {
            $incompleteBecause = $exhaustionReasons[$code];

            // The helper's own last assistant content, if any, else empty
            // (contracts/delegation-protocol-meta-tool.md) -- every prior
            // iteration's assistant/tool messages are already persisted on
            // the helper's own conversation by the time run() returns.
            $partialResult = (string) ($helperConversation->messages()
                ->where('role', 'assistant')
                ->orderByDesc('created_at')
                ->value('content') ?? '');

            // 099-result-aggregation (FR-016): a bound-exceeded delegation
            // is System-detected partial success -- result_output stays
            // null since schema validation was never reached on an
            // exhausted run (research.md D3).
            $resultSummary = Str::limit($partialResult, 500);
            $stoppedByTaskBudget = $code === 'task_budget_reached';
            $resultUndone = $stoppedByTaskBudget
                ? app(TaskBudgetText::class)->helperStopped()
                : "Reached its {$incompleteBecause} before finishing.";
            $boundReason = $stoppedByTaskBudget ? 'task_budget' : 'bound_exceeded';

            $delegation->status = 'exhausted';
            $delegation->completed_at = now();
            $delegation->outcome_summary = $resultSummary;
            $delegation->result_status = 'partial';
            $delegation->result_reason = $boundReason;
            $delegation->result_output = null;
            $delegation->result_summary = $resultSummary;
            $delegation->result_undone = $resultUndone;
            $delegation->result_truncated = false;
            $delegation->save();

            $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

            $sixFieldResult = [
                'status' => 'partial',
                'summary' => $resultSummary,
                'output' => null,
                'undone' => $resultUndone,
                'truncated' => false,
                'reason' => $boundReason,
            ];
            if ($stoppedByTaskBudget) {
                $sixFieldResult['stopped_by'] = 'task_budget';
            }

            $this->closeDelegationAction(
                $actionId,
                ActionOutcome::Unfinished,
                null,
                json_encode($sixFieldResult),
            );

            return array_merge(
                ['delegation_id' => $delegation->id, 'helper' => $helperAgent->name],
                $sixFieldResult,
            );
        }

        // 100-subagent-tool-restrictions (US4, research.md D5, contracts
        // §4): a 'confirmation_required' return from the nested run() call
        // means the helper's own only viable next operation required
        // explicit confirmation -- something no one is present to answer
        // inside a delegated run. This must be diagnosable as its own
        // distinct result_reason, not folded into the generic 'no_output'
        // fallback below (which would make it indistinguishable from a
        // provider reply with no choices at all). The operation was never
        // executed on this path, so result_output stays null exactly like
        // every other failure branch (FR-007).
        if (($rawResult['status'] ?? null) === 'confirmation_required') {
            $resultSummary = 'This action requires your explicit confirmation and could not be completed automatically.';
            $resultUndone = 'Everything -- the task could not be completed.';

            $delegation->status = 'failed';
            $delegation->completed_at = now();
            $delegation->outcome_summary = $resultSummary;
            $delegation->result_status = 'failure';
            $delegation->result_reason = 'confirmation_required';
            $delegation->result_output = null;
            $delegation->result_summary = $resultSummary;
            $delegation->result_undone = $resultUndone;
            $delegation->result_truncated = false;
            $delegation->save();

            $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

            $sixFieldResult = [
                'status' => 'failure',
                'summary' => $resultSummary,
                'output' => null,
                'undone' => $resultUndone,
                'truncated' => false,
                'reason' => 'confirmation_required',
            ];

            $this->closeDelegationAction($actionId, ActionOutcome::Failure, $resultSummary, json_encode($sixFieldResult));

            return array_merge(
                ['delegation_id' => $delegation->id, 'helper' => $helperAgent->name],
                $sixFieldResult,
            );
        }

        // 134-resumable-long-tasks: the helper's run was interrupted and could
        // not be continued (the resumer stopped it with a report). The task
        // that delegated to it is told so, as a failure of its own kind
        // rather than "no output".
        if ($code === 'unresumable') {
            $resultSummary = app(TaskResumeText::class)->helperCouldNotResume();
            $resultUndone = 'Everything -- the task could not be completed.';

            $delegation->status = 'failed';
            $delegation->completed_at = now();
            $delegation->outcome_summary = $resultSummary;
            $delegation->result_status = 'failure';
            $delegation->result_reason = 'interrupted';
            $delegation->result_output = null;
            $delegation->result_summary = $resultSummary;
            $delegation->result_undone = $resultUndone;
            $delegation->result_truncated = false;
            $delegation->save();

            $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

            $sixFieldResult = [
                'status' => 'failure',
                'summary' => $resultSummary,
                'output' => null,
                'undone' => $resultUndone,
                'truncated' => false,
                'reason' => 'interrupted',
            ];

            $this->closeDelegationAction($actionId, ActionOutcome::Failure, $resultSummary, json_encode($sixFieldResult));

            return array_merge(
                ['delegation_id' => $delegation->id, 'helper' => $helperAgent->name],
                $sixFieldResult,
            );
        }

        // Neither completed nor a recognized ceiling: every other shape
        // run() can return without throwing -- 'No response from LLM' (a
        // provider reply with no choices), an 'agent_access_revoked' stop
        // -- is a non-completion, and must reach the parent as one.
        // Reporting it as 'completed' would hand the parent a failure
        // message dressed as a result and leave the Delegation row
        // permanently in_progress, contradicting both FR-008/SC-004 and
        // data-model.md §1's own "updated once to a terminal state after
        // it returns (or throws)".
        $failureReason = Str::limit(
            (string) ($content !== '' ? $content : 'The helper\'s run ended without producing a result.'),
            500,
        );

        // 099-result-aggregation (Grounding note item 6, research.md D3):
        // the provider-returned-no-choices-at-all case (and any other
        // non-completing, non-ceiling-coded return) is reported as
        // result_reason: 'no_output' -- schema validation was never reached
        // on this path either, so result_output stays null (FR-007).
        $resultSummary = 'The helper\'s run ended without producing a result.';
        $resultUndone = 'Everything -- the task could not be completed.';

        $delegation->status = 'failed';
        $delegation->completed_at = now();
        $delegation->outcome_summary = $failureReason;
        $delegation->result_status = 'failure';
        $delegation->result_reason = 'no_output';
        $delegation->result_output = null;
        $delegation->result_summary = $resultSummary;
        $delegation->result_undone = $resultUndone;
        $delegation->result_truncated = false;
        $delegation->save();

        $this->broadcast(fn () => event(new DelegationUpdated($delegation->id)));

        $sixFieldResult = [
            'status' => 'failure',
            'summary' => $resultSummary,
            'output' => null,
            'undone' => $resultUndone,
            'truncated' => false,
            'reason' => 'no_output',
        ];

        $this->closeDelegationAction($actionId, ActionOutcome::Failure, $failureReason, json_encode($sixFieldResult));

        return array_merge(
            ['delegation_id' => $delegation->id, 'helper' => $helperAgent->name],
            $sixFieldResult,
        );
    }

    /**
     * The delegation's action on its delegator's step, closed with the
     * delegation's result: unless an earlier stop of that step (the
     * delegator's own, after an interruption) already closed it.
     */
    private function closeDelegationAction(?string $actionId, ActionOutcome $outcome, ?string $failureReason = null, ?string $content = null): void
    {
        if ($actionId === null) {
            return;
        }

        try {
            if (DB::table('agent_run_actions')->where('id', $actionId)->where('outcome', '!=', ActionOutcome::InProgress->value)->exists()) {
                return;
            }
        } catch (\Throwable) {
            // no trace tables to consult: close it as always
        }

        $this->runTraceRecorder->closeAction($actionId, $outcome, $failureReason, $content);
    }

    /**
     * 101-parallel-subagent-execution (research.md D1/D3/D4 layer 2,
     * contracts §1): bounded-polls $validRows (keyed by tool_call_id) until
     * every row reaches a terminal status, then force-finalizes whatever
     * is still not, unconditionally -- matching research.md D4 layer 2
     * verbatim: "If any member is still non-terminal when this deadline
     * passes, the parent force-finalizes it directly... and then proceeds
     * exactly as if that member had reported failure on its own." There is
     * no carve-out for the case where NO member of the batch ever showed
     * any progress at all (Phase 7 Polish reconciliation, 2026-08-14):
     * an earlier revision of this method returned early without
     * finalizing anything whenever every row was still 'queued' at the
     * deadline, reasoning that it could not distinguish "the queue is
     * genuinely down" from "nothing has looked at this batch yet". That
     * distinction is real, but it does not justify skipping
     * force-finalization -- doing so left every row 'queued' indefinitely
     * (until the scheduled resolve-stalled-delegations sweep,
     * layer 3, eventually got to it, up to stale_after_minutes later) while
     * delegateBatch() itself still returned immediately once its own
     * bounded deadline passed, reconstructing a six-field result from a
     * row that was never terminal -- every result_* column null, since
     * they are only ever populated on a terminal transition. That is a
     * dishonest, not merely delayed, account of the member's outcome
     * (violates FR-004/FR-005/FR-010's "the parent must eventually receive
     * a COMBINED result", not a combined result standing in front of rows
     * still mid-flight). Whether the queue is down or merely hasn't looked
     * yet, this method's own bounded deadline (below) has already passed
     * either way, so the correct action is the same one layer 2 always
     * takes for a non-terminal row at its deadline: force-finalize it
     * honestly as 'exhausted'/'batch_join_timeout'. The scheduled sweep
     * (layer 3) remains the backstop for the case THIS layer cannot cover
     * at all -- the parent's own process dying before this method ever
     * gets to run its own deadline check -- not for the case where it does
     * run but finds zero progress.
     *
     * The bound is `max(member deadlines) + a small fixed grace period`,
     * exactly research.md D4 layer 2's own wording -- applied UNIFORMLY to
     * every non-terminal row regardless of whether it currently reads
     * 'queued' or 'in_progress'. Each row's own deadline is first computed
     * the moment this loop first observes that row (admission-time +
     * max_seconds + the shared grace period), and is never recomputed
     * afterwards even if the row later transitions from 'queued' to
     * 'in_progress'.
     *
     * Reconciliation fix (roadmap.implement step 5, post-Phase-7): an
     * earlier revision bounded a still-'queued' row to the flat grace
     * period ALONE (no max_seconds), reasoning that "queue pickup latency"
     * -- the grace period's own, narrow justification -- is all a merely-
     * dispatched-but-not-yet-picked-up row is owed. That conflated two
     * different reasons a row can still be 'queued': genuine pickup
     * latency (seconds), and a member legitimately WAITING BEHIND A FULL
     * CONCURRENCY CEILING for a slot to free (FR-006/US4's own explicit
     * "wait and begin only as running slots free up" guarantee, and the
     * Edge Cases section's "must still eventually run and account for
     * every part -- nothing is silently dropped because it had to wait for
     * a slot"). Since a running member's own legitimate work can take up
     * to max_seconds (spec.md SC-001's own example: ~2 minutes), bounding
     * a queued sibling to just the grace period (a handful of seconds)
     * meant ANY batch whose size exceeded the concurrency ceiling would
     * have its excess members routinely force-finalized as 'exhausted'/
     * 'batch_join_timeout' long before the ceiling could possibly free up
     * -- the opposite of US4 Acceptance Scenario 3's "every part is
     * included exactly as if the ceiling had never constrained it". A row
     * still 'queued' now gets the identical max_seconds + grace budget an
     * 'in_progress' row already had, so a member waiting on a real,
     * eventually-freed ceiling slot is given the same chance to actually
     * be admitted and run as one that got a slot immediately. This
     * uniform bound still applies whether one member of the batch has
     * shown progress or none has -- the wait is never open-ended in
     * either case, and a genuinely dead queue (nothing ever picks up any
     * job) is still caught, just at the same bound a hung in_progress
     * member always was.
     *
     * @param array<string, Delegation> $validRows
     */
    private function joinWait(array $validRows, ?\Closure $whileWaiting = null): void
    {
        $ids = array_values(array_map(fn (Delegation $d) => $d->id, $validRows));
        if (empty($ids)) {
            return;
        }

        $maxSeconds = (int) config('llm-client.delegation.max_seconds', 120);
        $graceSeconds = self::JOIN_WAIT_GRACE_SECONDS;
        $pollIntervalMs = max(1, (int) config('llm-client.delegation.concurrency.join_poll_interval_ms', 200));

        $deadlines = [];
        $byId = [];
        foreach ($validRows as $member) {
            $byId[$member->id] = $member;
        }

        while (true) {
            app(\ClarionApp\LlmClient\Contracts\FaultInjector::class)->reach('during_join_wait');

            // The parent waiting on its helpers is alive; the beat is throttled.
            $waitingRunId = Context::get('run_id');
            if (is_string($waitingRunId) && $waitingRunId !== '') {
                app(ActionLiveness::class)->beat($waitingRunId);
            }

            // A caller that owns something other than a run (a multi-opinion
            // request's finisher) keeps its own lease alive here.
            if ($whileWaiting !== null) {
                $whileWaiting();
            }

            $rows = Delegation::whereIn('id', $ids)->get(['id', 'status']);
            $now = now();
            $anyStillWaiting = false;

            foreach ($rows as $row) {
                if (in_array($row->status, ['completed', 'exhausted', 'failed'], true)) {
                    continue;
                }

                // Uniform deadline (queued or in_progress alike): the
                // per-member max_seconds bound plus the shared grace
                // period, anchored the first moment this loop observes
                // the row -- never recomputed on a later status change.
                if (!isset($deadlines[$row->id])) {
                    $deadlines[$row->id] = $now->copy()->addSeconds($maxSeconds + $graceSeconds);
                }

                // A member whose helper lost its worker is resumed, not
                // waited out: it is handed to a member job in resume mode and
                // given one more full allowance, once per interruption.
                if ($row->status === 'in_progress' && isset($byId[$row->id]) && $this->resumeMemberIfInterrupted($byId[$row->id]->fresh() ?? $byId[$row->id])) {
                    $base = $deadlines[$row->id]->gt($now) ? $deadlines[$row->id] : $now;
                    $deadlines[$row->id] = $base->copy()->addSeconds($maxSeconds + $graceSeconds);
                    $this->renewWaitingLease($maxSeconds + $graceSeconds);
                }

                if ($now->lt($deadlines[$row->id])) {
                    $anyStillWaiting = true;
                }
            }

            if (!$anyStillWaiting) {
                break;
            }

            usleep($pollIntervalMs * 1000);
        }

        // Unconditional: force-finalize whatever is still non-terminal once
        // the loop's own bounded deadline passes, regardless of whether any
        // member of the batch ever showed progress (see this method's own
        // doc above -- the zero-progress case is not a reason to leave rows
        // 'queued' indefinitely).
        $stillPending = Delegation::whereIn('id', $ids)
            ->whereIn('status', ['queued', 'in_progress'])
            ->get();

        foreach ($stillPending as $delegation) {
            $this->forceFinalizeBatchJoinTimeout($delegation);
        }
    }

    /**
     * The task waiting on its members keeps its own lease over the extra
     * allowance a resumed member is given, so the wait is not mistaken for a
     * dead worker. A lease this process no longer holds is not its to renew.
     */
    private function renewWaitingLease(int $seconds): void
    {
        $runId = Context::get('run_id');
        if ($runId === null) {
            return;
        }

        try {
            app(RunCheckpoint::class)->renewLease((string) $runId, $seconds + (int) config('llm-client.resume.lease_grace_seconds', 30));
        } catch (\Throwable) {
            // not held here (a delegation made outside a checkpointed run)
        }
    }

    /**
     * 110-delegation-deadlock-timeout (FR-013, spec.md Edge Cases: "a late
     * result arriving from a participant after its chain has already been
     * stopped MUST be discarded rather than applied to a chain that has
     * already reached a resolved state").
     *
     * The generalized stalled-chain sweep (ResolveStalledDelegationsCommand,
     * research.md D3) can now force-finalize a SOLO delegation's row while
     * the process that owns it is in fact still alive -- staleness plus
     * idleness is strong evidence a process is gone, never proof of it, and
     * finalizeStalledChain() deliberately finalizes a trigger row's
     * ancestors without re-checking their own idleness at all. When such a
     * still-alive process finally returns, runDelegatedTask()'s own terminal
     * write would otherwise overwrite the already-resolved row (flipping
     * 'exhausted'/'chain_stalled' back to 'completed'), fire a second
     * DelegationUpdated for the same row, and re-close an already-closed
     * run-trace action -- three contradictory accounts of one stop.
     *
     * Re-reading the persisted status immediately before that write -- the
     * same terminal-status guard forceFinalizeBatchJoinTimeout()/
     * forceFinalizeStalledDelegation()/recordBatchMemberTimeoutOrFailure()
     * already apply to their own writes, just applied on the completion path
     * that had none -- discards the late result instead and hands the caller
     * back whatever the chain actually resolved to, reconstructed by the
     * existing sixFieldResultFromRow(). One extra O(1) read per delegation,
     * on a path that has just made at least one model call.
     *
     * Returns null (the ordinary case) whenever the row is still
     * non-terminal, leaving every existing write path untouched.
     */
    private function discardedLateResult(Delegation $delegation): ?array
    {
        $persisted = Delegation::find($delegation->id);

        if ($persisted === null || !in_array($persisted->status, ['completed', 'exhausted', 'failed'], true)) {
            return null;
        }

        Log::warning('DelegationService: discarding a late delegation result against an already-resolved row', [
            'delegation_id' => $delegation->id,
            'resolved_status' => $persisted->status,
            'resolved_reason' => $persisted->result_reason,
        ]);

        return $this->sixFieldResultFromRow($persisted);
    }

    /**
     * 101-parallel-subagent-execution: converts a terminal Delegation row's
     * own result_* columns back into the six-field delegate_to_helper
     * tool-result shape (contracts §1) plus delegation_id/helper -- the
     * same shape runDelegatedTask() returns in-process, reconstructed here
     * from the persisted row because a batch member's own execution
     * happens inside a separate job dispatch, decoupled from
     * delegateBatch()'s own return.
     */
    private function sixFieldResultFromRow(Delegation $delegation): array
    {
        $decodedOutput = $delegation->result_output !== null ? json_decode($delegation->result_output, true) : null;

        $helperName = Agent::withTrashed()->find($delegation->helper_agent_id)?->name ?? $delegation->helper_agent_id;

        $result = [
            'delegation_id' => $delegation->id,
            'helper' => $helperName,
            'status' => $delegation->result_status,
            'summary' => $delegation->result_summary,
            'output' => $decodedOutput,
            'undone' => $delegation->result_undone,
            'truncated' => (bool) $delegation->result_truncated,
            'reason' => $delegation->result_reason,
        ];
        if ($delegation->result_reason === 'task_budget') {
            $result['stopped_by'] = 'task_budget';
        }

        return $result;
    }

    /**
     * 110-delegation-deadlock-timeout (Phase 4/US2, research.md D2,
     * data-model.md "Idle duration", contracts/delegation-chain-bounds.md
     * §2): whether $delegation has had no run-trace action activity
     * (opened or closed) within `delegation.idle_after_minutes` -- the
     * signal that distinguishes a genuinely stuck chain from one that is
     * merely old but still working (used only by the generalized sweep,
     * never to gate an in-flight hop's own execution).
     *
     * Resolves the helper run via the SAME helperRunIdFor() lookup already
     * used elsewhere in this class (by helper_conversation_id, kind
     * Interactive, oldest) -- this does not require helper_run_id to
     * already be populated on the row, since that column is only ever
     * written once a delegation reaches a terminal state through the
     * normal, non-stalled path.
     *
     * If there is no run at all, or a run with no agent_run_actions rows
     * at all, activity is judged against the delegation's own started_at
     * instead -- never having produced a single action after
     * idle_after_minutes counts as idle just as much as having gone quiet
     * after producing some.
     *
     * Public (not private, despite this feature's own tasks.md phrasing
     * it as "e.g. private"): ResolveStalledDelegationsCommand's new solo
     * branch (T026) filters candidate rows through this exact method, so
     * the sweep's eligibility decision and this class's own notion of
     * idleness can never independently drift apart.
     */
    public function isIdle(Delegation $delegation): bool
    {
        $idleCutoff = now()->subMinutes((int) config('llm-client.delegation.idle_after_minutes', 15));

        $runId = $this->helperRunIdFor($delegation->helper_conversation_id);

        if ($runId === null) {
            return $delegation->started_at->lt($idleCutoff);
        }

        $lastActivity = null;
        foreach (['started_at', 'ended_at'] as $column) {
            $value = DB::table('agent_run_actions')->where('run_id', $runId)->max($column);
            if ($value === null) {
                continue;
            }

            $timestamp = \Carbon\Carbon::parse($value);
            if ($lastActivity === null || $timestamp->gt($lastActivity)) {
                $lastActivity = $timestamp;
            }
        }

        if ($lastActivity === null) {
            return $delegation->started_at->lt($idleCutoff);
        }

        return $lastActivity->lt($idleCutoff);
    }

    /**
     * The run id the helper's own run() call opened -- not readable from
     * Context after the call returns (closeRun() has already cleared it by
     * then), so resolved from the run trace itself, scoped to the ephemeral
     * helper conversation (one delegation, one nested run, never reused).
     */
    private function helperRunIdFor(string $helperConversationId): ?string
    {
        // Scoped to the INTERACTIVE run and to the OLDEST one, never simply
        // the newest run on the conversation: a helper conversation starts
        // untitled, so run()'s own first-exchange title generation opens a
        // second, system_initiated run against the very same conversation a
        // moment later. Taking the newest row therefore linked the title
        // job instead of the helper's own work -- pointing the RunDiagram
        // drill-down at the wrong trace, and (worse) breaking
        // DelegationQuery::costForRun()'s transitive walk, which looks for
        // further delegations whose parent_run_id is this id and would
        // never match a title run.
        return DB::table('agent_runs')
            ->where('conversation_id', $helperConversationId)
            ->where('kind', RunKind::Interactive->value)
            ->orderBy('created_at')
            ->value('id');
    }

    /**
     * The currently open (still in_progress) step for a run, or null --
     * used to anchor the ActionType::Delegation action on the parent's
     * own current step (research.md D7). openAction()/closeAction() both
     * no-op gracefully on a null id, so a run with no open step (or with
     * tracing disabled entirely) is handled for free.
     */
    private function currentOpenStepId(?string $runId): ?string
    {
        if ($runId === null) {
            return null;
        }

        return DB::table('agent_run_steps')
            ->where('run_id', $runId)
            ->where('end_state', RunEndState::InProgress->value)
            ->orderByDesc('position')
            ->value('id');
    }

    /**
     * The helper's sole seed message -- the entire content that crosses
     * the isolation boundary (contracts/delegation-protocol-meta-tool.md).
     * Composed as plain text, never routed through appendBoundInstructions()
     * or any other shared formatting hook, so it rides through the
     * ordinary formatting/budgeting pipeline like any other message
     * content once run() persists it.
     */
    private function composeSeedMessage(string $task, ?string $context): string
    {
        $contextSection = ($context !== null && $context !== '') ? $context : '(none provided)';

        return "You are a helper agent carrying out a task delegated to you by another\n"
            ."agent. You can see only this task and the context below — nothing else\n"
            ."from the delegating agent's own conversation. Stay within the stated task;\n"
            ."do not expand your work beyond it. If you are missing information you need\n"
            ."to complete it, say so plainly rather than guessing or inventing an answer.\n"
            ."\n"
            ."## Task\n"
            .$task."\n"
            ."\n"
            ."## Context\n"
            .$contextSection;
    }

    /**
     * 106-multi-agent-run-view (US2, research.md D4): the verbatim
     * three-line try/catch-and-log shape RunTraceRecorder/ManagerService/
     * SequenceService already use for their own broadcast() helpers -- a
     * broadcast failure must never change delegate()'s/delegateBatch()'s
     * own return value, nor prevent the row write it accompanies from
     * succeeding.
     */
    private function broadcast(\Closure $emit): void
    {
        try {
            $emit();
        } catch (\Throwable $e) {
            Log::warning('DelegationService: broadcast failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
