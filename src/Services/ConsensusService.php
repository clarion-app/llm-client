<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Exceptions\ConsensusNoEligibleContributorsException;
use ClarionApp\LlmClient\Exceptions\ConsensusTaskBudgetUnavailableException;
use ClarionApp\LlmClient\Models\AgentHelperAssignment;
use ClarionApp\LlmClient\Models\ConsensusRequest;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Models\ModelPrice;
use ClarionApp\LlmClient\Models\TaskBudget;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Support\Decimal;
use ClarionApp\LlmClient\ValueObjects\ModelRole;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\RoleResolution;
use Illuminate\Support\Facades\Log;

/**
 * The single write path for a multi-opinion request (104-multi-agent-
 * consensus, data-model.md §3, contracts/consensus-reconciliation-
 * contract.md §1). Mirrors DelegationService's/ManagerService's role as
 * the sole owner of its own table.
 *
 * dispatch() and finalize() are both public: dispatch() calls finalize()
 * itself, internally, for the batch branch only (contracts §1's own
 * pipeline diagram nests "ConsensusService::finalize($request, $results)"
 * directly under dispatch()'s "count >= max(2, min_contributor_count)"
 * branch, immediately after delegateBatch() returns -- finalize() needs
 * $batchResults, which only dispatch() has in memory at that point, so no
 * external caller could invoke it standalone for a real batch anyway).
 * finalize() stays public and independently callable because
 * ConsensusServiceFinalizeTest exercises it directly against a fixture
 * ConsensusRequest + a directly-constructed six-field $batchResults array,
 * without needing a real delegateBatch() call.
 */
class ConsensusService
{
    /**
     * contracts/consensus-reconciliation-contract.md §2: verbatim, never
     * model-composed for this classification -- a fixed string removes any
     * risk of the judge's own reconciled_answer drifting into a hedge that
     * reads like an actual answer (FR-007).
     */
    private const NO_CONSENSUS_STATEMENT = 'No consensus was reached — the contributors\' answers could not be '
        .'reconciled into a shared, defensible position. See each contributor\'s individual answer.';

    /** The column `failure_reason` is cut to. */
    private const FAILURE_REASON_LENGTH = 255;

    private ?ConsensusFinishLease $lease = null;

    public function __construct(
        private readonly DelegationService $delegationService,
        private readonly ConsensusReconciliationJudge $judge,
        private readonly RoleResolver $roleResolver,
        private readonly CostEstimator $costEstimator,
        private readonly UsageEstimator $usageEstimator,
    ) {}

    /**
     * This finisher's lease. Resolved once and kept: the holder name must not
     * change while one finisher is at work, even if the container is reset
     * around it (a worker handling another job meanwhile).
     */
    public function finishLease(): ConsensusFinishLease
    {
        return $this->lease ??= app(ConsensusFinishLease::class);
    }

    /**
     * @throws ConsensusNoEligibleContributorsException when zero contributors
     *   are eligible, or two-or-more but still fewer than
     *   consensus.min_contributor_count (only reachable when an installation
     *   raises that config above its default of 2) -- no ConsensusRequest
     *   row is created for either refusal.
     * @throws ConsensusTaskBudgetUnavailableException when the request's own
     *   task budget cannot be opened -- refused before any row is created or
     *   any contributor is asked, never run on the conversation's own task.
     */
    public function dispatch(Conversation $conversation, string $question): ConsensusRequest
    {
        $ownerUserId = (string) $conversation->user_id;
        $agentId = $conversation->agent_id;

        $eligible = $this->eligibleContributors($agentId);
        $eligibleCount = $eligible->count();
        $minRequired = (int) config('llm-client.consensus.min_contributor_count', 2);

        // **Branch order is load-bearing** (Grounding notes, contracts §1):
        // "exactly one eligible" MUST be evaluated BEFORE any comparison
        // against min_contributor_count. Reversing this would make the
        // default min_contributor_count of 2 swallow the single-contributor
        // case into the 422 refusal below, breaking FR-016.
        if ($eligibleCount === 0) {
            throw new ConsensusNoEligibleContributorsException(0, $minRequired);
        }

        if ($eligibleCount === 1) {
            return $this->onOwnTaskBudget($conversation, fn (string $taskBudgetId, \stdClass $slot) => $this->dispatchSingleContributorFallback($conversation, $question, $eligible->first(), $taskBudgetId, $slot));
        }

        if ($eligibleCount < $minRequired) {
            throw new ConsensusNoEligibleContributorsException($eligibleCount, $minRequired);
        }

        return $this->onOwnTaskBudget($conversation, fn (string $taskBudgetId, \stdClass $slot) => $this->dispatchBatch($conversation, $question, $eligible, $ownerUserId, $taskBudgetId, $slot));
    }

    /**
     * Runs the request on a task budget of its own, which every contributor
     * works under; the conversation keeps pointing at its own task. Fails
     * closed: a request whose task cannot be opened is refused rather than
     * letting its contributors fall back to the conversation's task. A
     * request that ends with an error ends its task too (a no-op when
     * finalize() already ended it), unless another finisher holds the request
     * by then: that one ends it.
     *
     * @param  \Closure(string, \stdClass): ConsensusRequest  $dispatch  the stdClass
     *   receives `requestId` once the request row exists
     * @throws ConsensusTaskBudgetUnavailableException
     */
    private function onOwnTaskBudget(Conversation $conversation, \Closure $dispatch): ConsensusRequest
    {
        $tasks = app(TaskBudgetService::class);
        $task = $tasks->openForRequest($conversation, TaskBudget::SCOPE_CONSENSUS, null, null, false);
        if ($task === null) {
            throw new ConsensusTaskBudgetUnavailableException();
        }

        $slot = new \stdClass();
        $slot->requestId = null;

        try {
            return $dispatch($task->id, $slot);
        } catch (\Throwable $e) {
            $holds = $slot->requestId === null;
            if (!$holds) {
                try {
                    $holds = $this->finishLease()->renew((string) $slot->requestId);
                } catch (\Throwable) {
                    $holds = false;
                }
            }
            if ($holds) {
                $tasks->endRequestTask($task->id, false, 'failed');
            }

            throw $e;
        }
    }

    /**
     * Dry-run cost preview (contracts/consensus-api.md §4, tasks.md T032):
     * the identical eligible-count branch logic dispatch() uses (same
     * exceptions, same load-bearing "exactly one" ordering), but never
     * persists a ConsensusRequest row and never calls DelegationService at
     * all -- a pure computation over the resolved conversation's currently
     * active helper assignments.
     *
     * @return array{dispatched_count: int, estimated_additional_cost: ?string}
     * @throws ConsensusNoEligibleContributorsException mirrors dispatch()'s
     *   own 0 / (>=2 but below min_contributor_count) refusal exactly -- no
     *   row ever existed to leave behind either way, since this method
     *   never creates one.
     */
    public function estimateCost(Conversation $conversation, string $question): array
    {
        $ownerUserId = (string) $conversation->user_id;
        $agentId = $conversation->agent_id;

        $eligible = $this->eligibleContributors($agentId);
        $eligibleCount = $eligible->count();
        $minRequired = (int) config('llm-client.consensus.min_contributor_count', 2);

        if ($eligibleCount === 0) {
            throw new ConsensusNoEligibleContributorsException(0, $minRequired);
        }

        if ($eligibleCount === 1) {
            // Mirrors single_contributor_fallback's own null override
            // (contracts §5, consensus-api.md §4): no multi-opinion cost
            // would ever be incurred for a single contributor.
            return ['dispatched_count' => 1, 'estimated_additional_cost' => null];
        }

        if ($eligibleCount < $minRequired) {
            throw new ConsensusNoEligibleContributorsException($eligibleCount, $minRequired);
        }

        $defaultCount = (int) config('llm-client.consensus.default_contributor_count', 3);
        $selected = $eligible->take($defaultCount)->values();
        $selectedCount = $selected->count();

        $resolutions = [];
        foreach ($selected as $assignment) {
            $resolutions[] = $this->resolveContributorModel($ownerUserId);
        }

        return [
            'dispatched_count' => $selectedCount,
            'estimated_additional_cost' => $this->estimateAdditionalCost($conversation, $question, $resolutions, $selectedCount),
        ];
    }

    /**
     * finalize() -- called by dispatch()'s own batch branch immediately
     * after delegateBatch() returns (still within the same synchronous
     * request, research.md D5), and independently by
     * ConsensusServiceFinalizeTest against a directly-constructed fixture.
     *
     * @param  array<string, array<string, mixed>>  $batchResults  the six-field
     *   shape delegateBatch() returns, keyed by tool_call_id.
     * @param  ?string  $taskBudgetId  the request's task budget, ended here
     *   (completed when the request completed, else ended with its status).
     */
    public function finalize(ConsensusRequest $request, array $batchResults, ?string $taskBudgetId = null): bool
    {
        $won = false;

        try {
            $won = $this->finalizeRequest($request, $batchResults);

            return $won;
        } finally {
            // Only the finisher whose terminal write won ends the task; a
            // superseded one leaves that to the winner.
            if ($won && $taskBudgetId !== null) {
                app(TaskBudgetService::class)->endRequestTask($taskBudgetId, $request->status === 'completed', $request->status);
            }
        }
    }

    /** @return bool whether this finisher's terminal write won */
    private function finalizeRequest(ConsensusRequest $request, array $batchResults): bool
    {
        try {
            $successful = array_values(array_filter(
                $batchResults,
                fn (array $result) => in_array($result['status'] ?? null, ['success', 'partial'], true),
            ));
            $successfulCount = count($successful);

            $quorumRequired = (int) $request->quorum_required;

            if ($successfulCount < $quorumRequired) {
                $cost = $this->computeActualAdditionalCost($request, $successfulCount);

                return $this->endUnderLease($request, function () use ($request, $successfulCount, $cost) {
                    $request->successful_count = $successfulCount;
                    $request->status = 'insufficient_quorum';
                    $request->actual_additional_cost = $cost;
                });
            }

            $delegationIds = array_map(fn (array $result) => $result['delegation_id'], $successful);

            $delegations = Delegation::whereIn('id', $delegationIds)
                ->orderBy('started_at')
                ->get();

            $contributorAnswers = $delegations->map(fn (Delegation $delegation) => [
                'delegation_id' => $delegation->id,
                'helper_agent_id' => $delegation->helper_agent_id,
                'answer' => $delegation->result_reason === 'task_budget'
                    ? trim((string) $delegation->result_summary.' '.app(TaskBudgetText::class)->consensusStopped())
                    : (string) $delegation->result_summary,
            ])->all();

            $judgeConversation = $this->createJudgeConversation($request);

            // The judge call is one provider call with its own bound; the
            // lease is set to cover it before it starts. A finisher that no
            // longer holds the request makes no call and writes nothing.
            $judgeBound = (int) ceil(((int) config('llm-client.eval_judging.timeout_ms', 20000)) / 1000);
            if (!$this->finishLease()->renew((string) $request->id, $judgeBound)) {
                $this->logSuperseded($request, 'before the judge call');

                return false;
            }

            $judgeResult = $this->judge->reconcile($request->question, $contributorAnswers, $judgeConversation);

            if ($judgeResult->isReconciled()) {
                $reconciledAnswer = $judgeResult->classification === 'no_consensus'
                    ? self::NO_CONSENSUS_STATEMENT
                    : $judgeResult->reconciledAnswer;

                $cost = $this->computeActualAdditionalCost($request, $successfulCount);

                return $this->endUnderLease($request, function () use ($request, $judgeResult, $reconciledAnswer, $successfulCount, $cost) {
                    $request->successful_count = $successfulCount;
                    $request->agreement_classification = $judgeResult->classification;
                    $request->reconciled_answer = $reconciledAnswer;
                    $request->disagreement_detail = $judgeResult->classification === 'agreed'
                        ? null
                        : array_map(fn (array $position) => [
                            'position_summary' => $position['summary'],
                            'supporting_contributor_delegation_ids' => $position['supportingDelegationIds'],
                        ], $judgeResult->positions);

                    // Posted only now: after the holder check, inside the write.
                    $message = Message::create([
                        'conversation_id' => $request->conversation_id,
                        'content' => $reconciledAnswer,
                        'role' => 'assistant',
                        'user' => 'Clarion',
                        'responseTime' => 0,
                    ]);

                    $request->answer_message_id = $message->id;
                    $request->status = 'completed';
                    $request->actual_additional_cost = $cost;
                });
            }

            $cost = $this->computeActualAdditionalCost($request, $successfulCount);

            return $this->endUnderLease($request, function () use ($request, $judgeResult, $successfulCount, $cost) {
                $request->successful_count = $successfulCount;
                $request->status = 'failed';
                $request->failure_reason = $this->cutReason((string) $judgeResult->reason);
                $request->actual_additional_cost = $cost;
            });
        } catch (\Throwable $e) {
            // Crash-exposure discipline (research.md D5): an unexpected
            // exception anywhere above must still leave a terminal, honestly
            // labeled row -- never an unset one -- unless another finisher
            // already ended it.
            return $this->endUnderLease($request, function () use ($request, $e) {
                $request->status = 'failed';
                $request->failure_reason = $this->cutReason('unexpected error: '.$e->getMessage());
            });
        }
    }

    /**
     * The one terminal write of a request: it happens only while this
     * process still holds the request, and completes it.
     *
     * @param \Closure(): void $fill sets the terminal fields (and posts the answer)
     */
    private function endUnderLease(ConsensusRequest $request, \Closure $fill): bool
    {
        $won = $this->finishLease()->finishUnderLease((string) $request->id, function () use ($request, $fill) {
            $fill();
            $request->completed_at = now();
            $request->save();
        });

        if (!$won) {
            $this->logSuperseded($request, 'at its terminal write');
        }

        return $won;
    }

    private function logSuperseded(ConsensusRequest $request, string $where): void
    {
        Log::info('ConsensusService: the request was finished by another finisher; this one wrote nothing', [
            'request_id' => $request->id,
            'where' => $where,
        ]);
    }

    private function cutReason(string $reason): string
    {
        return mb_substr($reason, 0, self::FAILURE_REASON_LENGTH);
    }

    // -----------------------------------------------------------------
    // dispatch()'s two terminal branches
    // -----------------------------------------------------------------

    private function dispatchSingleContributorFallback(
        Conversation $conversation,
        string $question,
        AgentHelperAssignment $assignment,
        string $taskBudgetId,
        \stdClass $slot,
    ): ConsensusRequest {
        $lease = $this->finishLease();
        $request = ConsensusRequest::create([
            'conversation_id' => $conversation->id,
            'owner_user_id' => (string) $conversation->user_id,
            'coordinator_agent_id' => $conversation->agent_id,
            'question' => $question,
            'dispatched_count' => 1,
            'quorum_required' => null,
            'status' => 'single_contributor_fallback',
            'estimated_additional_cost' => null,
            'started_at' => now(),
        ] + $lease->bornHeld());
        $lease->created((string) $request->id);
        $slot->requestId = (string) $request->id;

        // The helper call is bounded by the join's own limit; the lease
        // covers it.
        if (!$lease->renew((string) $request->id, $lease->joinBound())) {
            $this->logSuperseded($request, 'before the helper call');

            return $request->fresh();
        }

        // 098's solo path -- deliberately NOT delegateBatch() (FR-016).
        // 134-resumable-long-tasks: a single consensus contributor is
        // resumed by the consensus mechanism, not a plain parent hop.
        $result = $this->delegationService->delegate($conversation, $assignment->helper_agent_id, $question, null, null, null, $taskBudgetId, ResumeDriver::Consensus->value);

        if (!$this->completeSingleContributor($conversation, $request, $result, $taskBudgetId)) {
            return $request->fresh();
        }

        return $request;
    }

    /**
     * What follows a single contributor's result: its answer is posted to the
     * conversation, and the request and its task end. Shared by the request
     * that ran straight through and one finished after an interruption.
     *
     * @param array<string, mixed> $result
     */
    private function completeSingleContributor(Conversation $conversation, ConsensusRequest $request, array $result, string $taskBudgetId): bool
    {
        // A contributor stopped by the request's task budget is reported as
        // such, as finalize() reports one of a batch: its partial answer is
        // kept and marked, and the request's task did not complete.
        $stoppedByTaskBudget = ($result['reason'] ?? null) === 'task_budget';
        $answer = (string) ($result['summary'] ?? '');
        if ($stoppedByTaskBudget) {
            $answer = trim($answer.' '.app(TaskBudgetText::class)->consensusStopped());
        }
        $successfulCount = in_array($result['status'] ?? null, ['success', 'partial'], true) ? 1 : 0;
        $completed = !$stoppedByTaskBudget && $successfulCount === 1;

        $won = $this->endUnderLease($request, function () use ($conversation, $request, $answer, $successfulCount) {
            $message = Message::create([
                'conversation_id' => $conversation->id,
                'content' => $answer,
                'role' => 'assistant',
                'user' => 'Clarion',
                'responseTime' => 0,
            ]);

            $request->reconciled_answer = $answer;
            $request->answer_message_id = $message->id;
            $request->successful_count = $successfulCount;
        });

        // The task ends only with a won write; a superseded finisher leaves
        // that to the winner.
        if ($won) {
            app(TaskBudgetService::class)->endRequestTask($taskBudgetId, $completed, $completed ? null : $request->status);
        }

        return $won;
    }

    private function dispatchBatch(
        Conversation $conversation,
        string $question,
        \Illuminate\Support\Collection $eligible,
        string $ownerUserId,
        string $taskBudgetId,
        \stdClass $slot,
    ): ConsensusRequest {
        $lease = $this->finishLease();
        $defaultCount = (int) config('llm-client.consensus.default_contributor_count', 3);
        $quorumFraction = (float) config('llm-client.consensus.quorum_fraction', 0.5);

        $selected = $eligible->take($defaultCount)->values();
        $selectedCount = $selected->count();

        $quorumRequired = max(2, (int) ceil($selectedCount * $quorumFraction));

        /** @var RoleResolution[] $resolutions */
        $resolutions = [];
        foreach ($selected as $assignment) {
            $resolutions[] = $this->resolveContributorModel($ownerUserId);
        }

        $independenceNote = $this->computeIndependenceNote($resolutions, $selectedCount);
        $estimatedAdditionalCost = $this->estimateAdditionalCost($conversation, $question, $resolutions, $selectedCount);

        $request = ConsensusRequest::create([
            'conversation_id' => $conversation->id,
            'owner_user_id' => $ownerUserId,
            'coordinator_agent_id' => $conversation->agent_id,
            'question' => $question,
            'dispatched_count' => $selectedCount,
            'quorum_required' => $quorumRequired,
            'status' => 'in_progress',
            'independence_note' => $independenceNote,
            'estimated_additional_cost' => $estimatedAdditionalCost,
            'started_at' => now(),
        ] + $lease->bornHeld());
        $lease->created((string) $request->id);
        $slot->requestId = (string) $request->id;

        $calls = [];
        foreach ($selected as $index => $assignment) {
            $calls[] = [
                'tool_call_id' => 'consensus_'.$index,
                'helper_agent_id' => $assignment->helper_agent_id,
                'task' => $question,
                'context' => null,
            ];
        }

        $requestId = (string) $request->id;
        $batchResults = $this->delegationService->delegateBatch($conversation, $calls, $taskBudgetId, fn () => $lease->heartbeat($requestId));

        // Naming the batch is data, and the lease is renewed with it; it is
        // refused once another finisher holds the request, which then owns
        // the request's end.
        $batchId = $this->batchIdFromResults($batchResults);
        if (!$lease->nameBatch($requestId, $batchId)) {
            $this->logSuperseded($request, 'when naming its batch');

            return $request->fresh();
        }
        $request->batch_id = $batchId;
        $request->syncOriginalAttribute('batch_id');

        $this->finalize($request, $batchResults, $taskBudgetId);

        return $request->fresh();
    }

    // -----------------------------------------------------------------
    // Finishing a request whose process was lost
    // -----------------------------------------------------------------

    /**
     * The request a contributor's run belongs to, when that request's own
     * process is gone: found from the contributor's delegation (the request
     * made it in the conversation, after the request began, with no run of
     * its own around it). A request whose finisher holds a live lease is
     * never returned. A request from before leases existed (no holder) is
     * still waiting on its contributors for the join's own bound, so it is
     * not taken over before that has passed.
     */
    public function requestOfContributorRun(string $helperRunId): ?string
    {
        $conversationId = \Illuminate\Support\Facades\DB::table('agent_runs')->where('id', $helperRunId)->value('conversation_id');
        $delegation = Delegation::where('helper_conversation_id', $conversationId)->first();
        if ($delegation === null) {
            return null;
        }

        $request = ConsensusRequest::where('conversation_id', $delegation->parent_conversation_id)
            ->whereIn('status', ['in_progress', 'single_contributor_fallback'])
            ->whereNull('completed_at')
            ->where('started_at', '<=', $delegation->started_at)
            ->where(function ($q) {
                $q->whereNull('finish_holder')
                    ->orWhere('finish_lease_expires_at', '<', now()->format('Y-m-d H:i:s.u'));
            })
            ->orderByDesc('started_at')
            ->first();
        if ($request === null) {
            return null;
        }

        if ($request->finish_holder === null) {
            $waiting = $this->finishLease()->joinBound();
            if ($request->started_at->gt(now()->subSeconds($waiting))) {
                return null;
            }
        }

        return (string) $request->id;
    }

    /**
     * Finish a request whose process was lost with its contributors still
     * working: finished contributors are reused, interrupted ones resumed,
     * unstarted ones run, and the request is reconciled and its answer posted
     * to the conversation and delivered on its channel, once. Runs only while
     * this process holds the request's lease (the job got it through claim());
     * a finisher that lost the lease writes nothing.
     */
    public function continueRequest(ConsensusRequest $request): void
    {
        $lease = $this->finishLease();
        $id = (string) $request->id;

        $request = ConsensusRequest::find($id);
        if ($request === null || $request->completed_at !== null
            || !in_array($request->status, ['in_progress', 'single_contributor_fallback'], true)) {
            return;
        }

        $conversation = Conversation::find($request->conversation_id);
        $contributors = $this->contributorsOf($request);
        if ($conversation === null || $contributors->isEmpty()) {
            // Nothing to resume: the process died before asking any
            // contributor, or the conversation is gone. Ended now, under this
            // finisher's lease, rather than lapsing lease after lease until
            // the interruption bound ends it.
            Log::warning('ConsensusService: a recovered request had nothing to resume and was ended unanswered', [
                'request_id' => $id,
                'conversation_found' => $conversation !== null,
            ]);
            $this->endUnanswered($request, $conversation, $contributors, $conversation === null
                ? 'the request could not be finished: its conversation is gone'
                : 'the request could not be finished: it stopped before any contributor was asked');

            return;
        }

        $taskBudgetId = $this->taskBudgetIdOf($contributors);

        if ($request->status === 'single_contributor_fallback') {
            if (!$lease->renew($id, $lease->joinBound())) {
                $this->logSuperseded($request, 'before the helper call');

                return;
            }

            $result = $this->delegationService->resumeDelegation($contributors->first(), ResumeDriver::Consensus->value);

            if (!$this->completeSingleContributor($conversation, $request->fresh(), $result, (string) $taskBudgetId)) {
                return;
            }
            $this->deliverAfterWin($conversation, $request->fresh());

            return;
        }

        $results = $this->delegationService->rejoin($contributors->all(), fn () => $lease->heartbeat($id));

        // The join may have outlasted this finisher's lease: another one
        // owns the request then, and this one writes nothing.
        if ($lease->isLost($id) || !$lease->renew($id)) {
            $this->logSuperseded($request, 'after the join');

            return;
        }

        $request = $request->fresh();
        // The batch is data here: named in the terminal write below.
        $request->batch_id = $contributors->first()->batch_id;

        if ($this->finalize($request, $results, $taskBudgetId !== null ? (string) $taskBudgetId : null)) {
            $this->deliverAfterWin($conversation, $request->fresh());
        }
    }

    /**
     * A request over the interruption bound: ended `failed` through the
     * lease, and only after that write won, reported to the user once and
     * its task ended.
     */
    public function endAfterRepeatedInterruptions(ConsensusRequest $request): void
    {
        $request = ConsensusRequest::find($request->id);
        if ($request === null || $request->completed_at !== null) {
            return;
        }

        $this->endUnanswered(
            $request,
            Conversation::find($request->conversation_id),
            $this->contributorsOf($request),
            'the request could not be finished after repeated interruptions',
        );
    }

    /**
     * Ends a request `failed` with $reason through the lease; only after that
     * write won, the "not answered" report is posted and delivered once and
     * the request's task ended.
     */
    private function endUnanswered(ConsensusRequest $request, ?Conversation $conversation, \Illuminate\Support\Collection $contributors, string $reason): void
    {
        $taskBudgetId = $this->requestTaskBudgetId($request, $contributors);

        $won = $this->endUnderLease($request, function () use ($request, $reason) {
            $request->status = 'failed';
            $request->failure_reason = $this->cutReason($reason);
        });
        if (!$won) {
            return;
        }

        try {
            if ($conversation !== null) {
                $this->deliverAfterWin($conversation, $request->fresh());
            }
        } finally {
            if ($taskBudgetId !== null) {
                app(TaskBudgetService::class)->endRequestTask((string) $taskBudgetId, false, 'failed');
            }
        }
    }

    /**
     * The request's task budget. Read from its first contributor's
     * conversation; with no contributor asked, it is the consensus task
     * opened on the request's conversation just before the request row,
     * provided no helper conversation already works under it (that would be
     * another request's).
     */
    private function requestTaskBudgetId(ConsensusRequest $request, \Illuminate\Support\Collection $contributors): ?string
    {
        if ($contributors->isNotEmpty()) {
            return $this->taskBudgetIdOf($contributors);
        }

        $task = TaskBudget::where('root_conversation_id', $request->conversation_id)
            ->where('scope', TaskBudget::SCOPE_CONSENSUS)
            ->where('state', \ClarionApp\LlmClient\ValueObjects\TaskBudgetState::Running->value)
            // The request's start is stored to the second; its task was
            // opened just before it, within that second or earlier.
            ->where('created_at', '<', $request->started_at->copy()->addSecond()->format('Y-m-d H:i:s.u'))
            ->orderByDesc('created_at')
            ->first();
        if ($task === null || Conversation::where('active_task_budget_id', $task->id)->exists()) {
            return null;
        }

        return (string) $task->id;
    }

    /** The request's task budget, read from its first contributor's conversation. */
    private function taskBudgetIdOf(\Illuminate\Support\Collection $contributors): ?string
    {
        if ($contributors->isEmpty()) {
            return null;
        }

        $id = Conversation::where('id', $contributors->first()->helper_conversation_id)->value('active_task_budget_id');

        return $id !== null ? (string) $id : null;
    }

    /** Delivery after a won write: a delivery failure never changes the outcome of the write. */
    private function deliverAfterWin(Conversation $conversation, ConsensusRequest $request): void
    {
        try {
            $this->deliverResumedAnswer($conversation, $request);
        } catch (\Throwable $e) {
            Log::error('ConsensusService: the finished request could not be delivered', [
                'request_id' => $request->id,
                'error_class' => get_class($e),
            ]);
        }
    }

    /** The request's contributor delegations, oldest first. */
    private function contributorsOf(ConsensusRequest $request): \Illuminate\Support\Collection
    {
        $query = Delegation::where('parent_conversation_id', $request->conversation_id)
            ->where('started_at', '>=', $request->started_at)
            ->where('origin', 'delegate_to_helper');

        if ($request->status === 'single_contributor_fallback') {
            return $query->whereNull('batch_id')->where('task', $request->question)->orderBy('started_at')->limit(1)->get();
        }

        $batchId = (clone $query)->where('parent_tool_call_id', 'like', 'consensus_%')->whereNotNull('batch_id')->orderBy('started_at')->value('batch_id');
        if ($batchId === null) {
            return collect();
        }

        return $query->where('batch_id', $batchId)->orderBy('started_at')->get();
    }

    /**
     * The answer of a request finished after an interruption reaches the
     * user: no request is waiting for it, so it is put on the conversation's
     * channel; a request that could not be answered says so.
     */
    private function deliverResumedAnswer(Conversation $conversation, ConsensusRequest $request): void
    {
        $poster = app(TaskNoticePoster::class);

        if ($request->answer_message_id !== null) {
            $poster->deliverText($conversation, (string) $request->reconciled_answer, (string) $request->answer_message_id);

            return;
        }

        $text = app(TaskResumeText::class)->consensusRequestNotAnswered();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $text,
            'role' => 'assistant',
            'user' => 'Clarion',
            'responseTime' => 0,
        ]);
        $poster->deliverText($conversation, $text, (string) $message->id);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * The active AgentHelperAssignment rows for a coordinator agent --
     * shared by dispatch() and estimateCost() so both branch identically on
     * eligible count (T032).
     */
    private function eligibleContributors(?string $agentId): \Illuminate\Support\Collection
    {
        return $agentId !== null
            ? AgentHelperAssignment::where('parent_agent_id', $agentId)->whereNull('deleted_at')->get()
            : collect();
    }

    /**
     * The resolved (provider_type, model) pair a given contributor would run
     * under -- currently always RoleResolver's own Inference-role
     * resolution for the owning user (there is no per-agent model override
     * in this codebase today, D7). Isolated in its own protected method,
     * rather than calling roleResolver->resolve() directly inline, so a
     * test can override this ONE seam (via a partial mock of this
     * non-final class) to construct a scenario where selected contributors
     * resolve to genuinely different models -- RoleResolver itself is
     * final and cannot be mocked directly when type-hinted (Mockery), and
     * its own resolution is deterministic per (role, userId) today, so
     * there is no other way to exercise the "contributors differ" branch
     * of the independence check under test.
     */
    protected function resolveContributorModel(string $ownerUserId): RoleResolution
    {
        return $this->roleResolver->resolve(ModelRole::Inference, $ownerUserId);
    }

    /**
     * Every delegateBatch() member shares one batch_id, but delegateBatch()
     * itself never returns it directly -- recovered here from the first
     * result that actually carries a delegation_id (a refused call, e.g.
     * an inactive helper agent, has neither).
     */
    private function batchIdFromResults(array $batchResults): ?string
    {
        foreach ($batchResults as $result) {
            $delegationId = $result['delegation_id'] ?? null;
            if ($delegationId !== null) {
                return Delegation::find($delegationId)?->batch_id;
            }
        }

        return null;
    }

    /**
     * FR-015/contracts §4: compares every selected contributor's resolved
     * (provider_type, model) pair -- never helper_agent_id, which always
     * differs across distinct helper agents regardless of what model each
     * one resolves to.
     *
     * @param  RoleResolution[]  $resolutions
     */
    private function computeIndependenceNote(array $resolutions, int $selectedCount): ?string
    {
        $pairs = [];
        foreach ($resolutions as $resolution) {
            if (!$resolution->hasEffectiveModel()) {
                continue;
            }
            $pairs[] = $resolution->server->provider_type->value.'|'.$resolution->model;
        }

        // Only claim a shared configuration when EVERY selected contributor
        // resolved to an effective model in the first place -- a mix of
        // "resolved" and "unresolved" is not verified-identical.
        if (count($pairs) !== count($resolutions) || $pairs === []) {
            return null;
        }

        $distinct = array_unique($pairs);
        if (count($distinct) > 1) {
            return null;
        }

        [$providerType, $model] = explode('|', $distinct[array_key_first($distinct)], 2);

        return "All {$selectedCount} contributors were configured to use the same underlying model "
            ."({$providerType}/{$model}); agreement among them does not indicate independent verification.";
    }

    /**
     * research.md D6, contracts §5 (T029 -- full formula): per contributor,
     * CostEstimator::estimate() prices only the conversation's already-
     * persisted message history -- the pending $question text has not been
     * saved as a Message yet, so it would under-count input by exactly that
     * text. The question's own input-token cost is therefore priced
     * separately, using the SAME resolved price's fresh_input_rate
     * CostEstimator itself uses internally, and added on top. The average
     * of that per-contributor total across every selected contributor,
     * times (selectedCount - 1), is the additional cost beyond one
     * contributor. A selected contributor with an unpriced/unresolvable
     * model contributes 0 to the average rather than aborting the whole
     * computation (graceful degradation, mirrors UnpricedModelPolicy's own
     * posture elsewhere in this package).
     *
     * @param  RoleResolution[]  $resolutions
     */
    private function estimateAdditionalCost(
        Conversation $conversation,
        string $question,
        array $resolutions,
        int $selectedCount,
    ): ?string {
        if ($selectedCount <= 1 || $resolutions === []) {
            return null;
        }

        $questionTokens = $this->usageEstimator->estimateInput($question);

        $amounts = [];
        foreach ($resolutions as $resolution) {
            if (!$resolution->hasEffectiveModel()) {
                $amounts[] = '0';
                continue;
            }

            $providerType = $resolution->server->provider_type->value;
            $model = $resolution->model;

            $estimated = $this->costEstimator->estimate($conversation->id, $providerType, $model);

            if ($estimated->unpriced || $estimated->amount === null) {
                $amounts[] = '0';
                continue;
            }

            $price = ModelPrice::currentFor($providerType, $model, now());
            $questionCost = $price !== null
                ? Decimal::round(bcdiv(bcmul((string) $questionTokens, (string) $price->fresh_input_rate, 20), '1000000', 20), 10)
                : '0';

            $amounts[] = bcadd($estimated->amount, $questionCost, 10);
        }

        $sum = array_reduce($amounts, fn (string $carry, string $amount) => bcadd($carry, $amount, 10), '0');
        $average = bcdiv($sum, (string) count($amounts), 10);

        return Decimal::round(bcmul($average, (string) ($selectedCount - 1), 10), 10);
    }

    /**
     * actual_additional_cost (contracts §5): sums usage_records.total_cost
     * over EVERY Delegation sharing this request's batch_id (not only the
     * successful ones -- a contributor that incurred a provider cost before
     * ultimately failing is still real spend), then subtracts one
     * contributor's average share.
     */
    private function computeActualAdditionalCost(ConsensusRequest $request, int $successfulCount): string
    {
        if ($request->batch_id === null) {
            return '0.0000000000';
        }

        $conversationIds = Delegation::where('batch_id', $request->batch_id)
            ->where('owner_user_id', $request->owner_user_id)
            ->pluck('helper_conversation_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($conversationIds === []) {
            return '0.0000000000';
        }

        $totalRaw = UsageRecord::whereIn('conversation_id', $conversationIds)
            ->selectRaw('SUM(total_cost) as cost')
            ->value('cost') ?? '0';

        $total = Decimal::round(Decimal::fromNumeric($totalRaw), 10);

        if ($successfulCount <= 0) {
            return $total;
        }

        return bcsub($total, bcdiv($total, (string) $successfulCount, 10), 10);
    }

    /**
     * One dedicated Conversation per finalize() call for the reconciliation
     * judge's own usage attribution -- mirrors EvalCaseExecutor's
     * dedicated-judge-conversation pattern, scoped to the real requesting
     * user (rather than a null/system user_id) since this is a real user's
     * spend, not a system eval.
     *
     * Protected (not private): ConsensusServiceFinalizeTest overrides this
     * one seam via a partial mock to force an unexpected exception inside
     * finalize()'s try block, proving the crash-exposure discipline
     * (research.md D5) without needing a way to make the never-throws
     * ConsensusReconciliationJudge throw, which it deliberately cannot do.
     */
    protected function createJudgeConversation(ConsensusRequest $request): Conversation
    {
        // The column has no default; the judge's own model is what the call will use.
        $judge = app(RoleResolver::class)->resolve(ModelRole::Judge, null);

        return Conversation::create([
            'user_id' => $request->owner_user_id,
            'server_id' => $judge->hasEffectiveModel() ? $judge->server->id : null,
            'model' => $judge->hasEffectiveModel() ? $judge->model : '',
            'title' => 'consensus-reconciliation:'.$request->id,
            'character' => 'Clarion',
            'channel' => 'consensus-reconciliation',
        ]);
    }
}
