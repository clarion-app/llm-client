<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Contracts\FaultInjector;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Exceptions\BudgetExceededException;
use ClarionApp\LlmClient\Exceptions\LeaseLost;
use Illuminate\Support\Sleep;
use ClarionApp\LlmClient\Exceptions\RateLimitExceededException;
use ClarionApp\LlmClient\Exceptions\PresetNotFoundException;
use ClarionApp\LlmClient\Exceptions\SchemaValidationError;
use ClarionApp\LlmClient\Exceptions\UnattendedActionRefusedException;
use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\AgentQuestion;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\ConversationHandoff;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\Models\ManagedTask;
use ClarionApp\LlmClient\Models\ManagedTaskPart;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Models\TaskWorkspaceEntry;
use ClarionApp\LlmClient\Providers\ProviderRegistry;
use ClarionApp\LlmClient\Services\SchemaValidator;
use ClarionApp\LlmClient\Services\StructuredOutputPresetRegistry;
use ClarionApp\LlmClient\Contracts\MemoryService as MemoryServiceContract;
use ClarionApp\LlmClient\Contracts\MemoryScope;
use ClarionApp\LlmClient\Contracts\EpisodicMemoryService as EpisodicMemoryServiceContract;
use ClarionApp\LlmClient\Contracts\DeclarativeMemoryService as DeclarativeMemoryServiceContract;
use ClarionApp\LlmClient\Events\AgentTurnCompleted;
use ClarionApp\LlmClient\Events\SchedulerTriggerRunRefused;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\ValueObjects\ContextManagementOutcome;
use ClarionApp\LlmClient\ValueObjects\ToolFailureCategory;
use ClarionApp\LlmClient\Services\AutoMemoryRetriever;
use ClarionApp\LlmClient\Services\ContextWindowBudgeter;
use ClarionApp\LlmClient\Services\ConversationCondenser;
use ClarionApp\LlmClient\Services\ToolResultCondenser;
use ClarionApp\LlmClient\ValueObjects\MemoryInjectionSection;
use ClarionApp\Backend\ApiManager;
use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\HttpQueue\HttpRequest;
use ClarionApp\LlmClient\ValueObjects\Operation;
use ClarionApp\LlmClient\ValueObjects\ActionOutcome;
use ClarionApp\LlmClient\ValueObjects\ActionType;
use ClarionApp\LlmClient\ValueObjects\BudgetWorkKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\ResumeMode;
use ClarionApp\LlmClient\ValueObjects\RunRelation;
use ClarionApp\LlmClient\ValueObjects\StepRef;
use ClarionApp\LlmClient\ValueObjects\PauseKind;
use ClarionApp\LlmClient\ValueObjects\PausedTurnContext;
use ClarionApp\LlmClient\ValueObjects\AskUserRequest;
use ClarionApp\LlmClient\ValueObjects\OpenQuestionRequest;
use ClarionApp\LlmClient\ValueObjects\QuestionRefusal;
use ClarionApp\LlmClient\ValueObjects\QuestionResolution;
use ClarionApp\LlmClient\ValueObjects\ConversationWorkDecision;
use ClarionApp\LlmClient\ValueObjects\DegradationDecision;
use ClarionApp\LlmClient\ValueObjects\RateLimitDecision;
use Illuminate\Support\Str;
use ClarionApp\LlmClient\Jobs\AgentStreamStepJob;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use ClarionApp\LlmClient\ValueObjects\StatedCeilings;
use ClarionApp\LlmClient\ValueObjects\TaskBudgetDecision;
use ClarionApp\LlmClient\ValueObjects\LoopState;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use GuzzleHttp\Client;

class AgentLoopService
{
    /**
     * The operationId of the page/text fetch operation (feature 111, US1).
     *
     * Results of this operation are wrapped in a source envelope (source.url +
     * untrusted-wrapped content) so the consulted-source manifest can be derived
     * from the run trace, and so the fetched body is treated as untrusted data.
     *
     * Public because AgentLoopStreamHandler records the same envelope on the
     * streaming path and must recognise the same operation.
     */
    /**
     * Marker key in an `ask_user` result meaning "pause this turn and ask
     * the user": the pause site opens the question instead of returning
     * the result to the model.
     */
    public const REQUIRES_USER_INPUT = '__requires_user_input';

    /** The channel of a delegated helper's own conversation. */
    private const DELEGATION_CHANNEL = 'agent-delegation';

    public const PAGE_TEXT_OPERATION_ID = 'clarionApp.llmClient.fetchPage.getTextFromUrl';

    /**
     * The operationId prefix every coding-workspace operation shares
     * (112-coding-agent, Foundational, D2, data-model.md §4). Used only by
     * enforceCodingProjectBinding() below — checked before, and
     * independent of, isOperationPermitted()/isConfirmationRequired(), so
     * a misconfigured tools.allow can never leak cross-project access.
     */
    private const CODING_WORKSPACE_OPERATION_PREFIX = 'clarionApp.llmClient.codingWorkspace.';

    /**
     * Resolved operationId strings (112-coding-agent, tasks.md T013) for
     * the two confirmed file mutations. Public, mirroring
     * PAGE_TEXT_OPERATION_ID's own visibility, because RunTraceQuery's
     * run-trace change-report fallback (US1, data-model.md §6) reads the
     * same identifiers back out of the action content these two
     * operationIds are recorded under (see
     * codingWorkspaceChangeActionContent() below).
     */
    public const CODING_WORKSPACE_WRITE_FILE_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.writeFile';
    public const CODING_WORKSPACE_DELETE_FILE_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.deleteFile';

    /**
     * 123-sandboxed-shell-execution, US1 (contracts/run-command.md,
     * research.md D2/D9). Named alongside the two mutation operationIds
     * above wherever this file's dispatch seams key off them: the
     * X-Llm-Client-Conversation-Id header-attachment condition
     * (executeApiCall()), the explicit internal-HTTP-call timeout (D2,
     * T017), and the untrusted-content output wrapping (D9, T018). Phase
     * 4 (US2) additionally adds this operationId to the
     * confirmation-relaxation check's operationId condition
     * (handleExecuteOperation()) -- not yet done as of this story.
     */
    public const CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.runCommand';

    /**
     * 125-language-runtime-execution, US1 (Grounding note 10). Widens
     * exactly four of the seven CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID
     * dispatch branches above (extraHeaders, commandTimeoutSeconds, the
     * confirmation_type ternary, buildCommandOutputEnvelope()) to also
     * match runCode -- the confirmation_relaxed bypass, the
     * command_allowlist bypass, and recordDeclinedCommandExecution() are
     * deliberately NOT widened (contracts/run-code.md §3).
     */
    public const CODING_WORKSPACE_RUN_CODE_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.runCode';

    /**
     * 126-git-operations-confirmation, Foundational (Grounding notes 9-10).
     * Four new operationIds, one per mutating git action, each eventually
     * wired into its own story's dispatch seams:
     *
     * - CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID (US4): create/switch a
     *   branch.
     * - CODING_WORKSPACE_GIT_COMMIT_OPERATION_ID (US2): stage and commit.
     * - CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID (US5): amend or
     *   reset history.
     * - CODING_WORKSPACE_GIT_PUSH_OPERATION_ID (US3): publish to a remote.
     *
     * Each of the four eventually participates in the STATUS_CONFIRM
     * dispatch branch (L4032 as of this writing) and its own new arm of
     * gitOperationConfirmationPreview() (created in US2, extended by
     * US3-US5) -- exactly one shared confirmation mechanism, not four
     * parallel ones. Unlike CODING_WORKSPACE_RUN_CODE_OPERATION_ID above,
     * none of the four is ever added to the confirmation_relaxed bypass
     * (L3931-3943) or the command_allowlist bypass (L3960-3974) -- a git
     * mutation is never eligible for either bypass, no matter how a
     * project's tools.allow/safety config is set (research.md D10). None
     * of the four is ever threaded through commandTimeoutSeconds
     * (L4388-4392) or buildCommandOutputEnvelope() (L4450-4459) either:
     * both are RUN_COMMAND/RUN_CODE-only concerns for wrapping a
     * long-running subprocess's raw stdout/stderr, and no git response
     * shape in this feature's contracts carries that pair -- deliberately
     * left unwidened for these four, not an oversight.
     */
    public const CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.gitBranch';

    public const CODING_WORKSPACE_GIT_COMMIT_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.gitCommit';

    public const CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.gitRewriteHistory';

    public const CODING_WORKSPACE_GIT_PUSH_OPERATION_ID = 'clarionApp.llmClient.codingWorkspace.gitPush';

    private McpToolRegistry $toolRegistry;
    private McpToolExecutor $toolExecutor;
    private OperationCache $operationCache;
    private ProviderRegistry $providerRegistry;
    private MessageFormatter $messageFormatter;
    private ToolFormatter $toolFormatter;
    private SchemaValidator $schemaValidator;
    private ?StructuredOutputPresetRegistry $presetRegistry;
    private ?MemoryServiceContract $memoryService;
    private ?EpisodicMemoryServiceContract $episodicMemoryService;
    private ?DeclarativeMemoryServiceContract $declarativeMemoryService;
    private ContextWindowBudgeter $contextWindowBudgeter;
    private ?ConversationCondenser $conversationCondenser;
    private ?ToolResultCondenser $toolResultCondenser;
    private PreferenceInjector $preferenceInjector;
    private ?AutoMemoryRetriever $autoMemoryRetriever;
    private ?MetricsRecorder $metricsRecorder;
    private ?RunTraceRecorder $runTraceRecorder;
    private ConversationAgentDefinitionResolver $agentDefinitionResolver;
    private EffectiveBoundResolver $effectiveBoundResolver;
    private TaskWorkspaceQuery $taskWorkspaceQuery;
    private RunTraceQuery $runTraceQuery;
    private OwnerScopedResultFilter $ownerScopedResultFilter;
    private GitOperationInspector $gitOperationInspector;

    /**
     * The raw McpToolExecutor::executeHttpCall()-shaped outcome of the
     * most recently dispatched execute_operation call (set in
     * executeApiCall(), cleared before every attempt). Consulted only by
     * dispatchExecuteOperationWithRetry() immediately after a dispatch
     * returns, to judge whether that attempt is worth retrying
     * (RetryEligibility::isTransient()) -- never read anywhere else, and
     * never populated for a call that never reached dispatch (a
     * validation refusal, an unknown operation, a coding-workspace
     * binding rejection).
     */
    private ?array $lastOperationDispatchOutcome = null;

    public function __construct(
        McpToolRegistry $toolRegistry,
        McpToolExecutor $toolExecutor,
        OperationCache $operationCache,
        ?ProviderRegistry $providerRegistry = null,
        ?MessageFormatter $messageFormatter = null,
        ?ToolFormatter $toolFormatter = null,
        ?SchemaValidator $schemaValidator = null,
        ?StructuredOutputPresetRegistry $presetRegistry = null,
        ?MemoryServiceContract $memoryService = null,
        ?EpisodicMemoryServiceContract $episodicMemoryService = null,
        ?DeclarativeMemoryServiceContract $declarativeMemoryService = null,
        ?ContextWindowBudgeter $contextWindowBudgeter = null,
        ?ConversationCondenser $conversationCondenser = null,
        ?ToolResultCondenser $toolResultCondenser = null,
        ?PreferenceInjector $preferenceInjector = null,
        ?AutoMemoryRetriever $autoMemoryRetriever = null,
        ?MetricsRecorder $metricsRecorder = null,
        ?RunTraceRecorder $runTraceRecorder = null,
        ?ConversationAgentDefinitionResolver $agentDefinitionResolver = null,
        ?EffectiveBoundResolver $effectiveBoundResolver = null,
        ?TaskWorkspaceQuery $taskWorkspaceQuery = null,
        ?RunTraceQuery $runTraceQuery = null,
        ?OwnerScopedResultFilter $ownerScopedResultFilter = null,
        ?GitOperationInspector $gitOperationInspector = null
    ) {
        $this->toolRegistry = $toolRegistry;
        $this->toolExecutor = $toolExecutor;
        $this->operationCache = $operationCache;
        $this->providerRegistry = $providerRegistry ?? new ProviderRegistry();
        $this->messageFormatter = $messageFormatter ?? new MessageFormatter();
        $this->toolFormatter = $toolFormatter ?? new ToolFormatter();
        $this->schemaValidator = $schemaValidator ?? new SchemaValidator();
        $this->presetRegistry = $presetRegistry;
        $this->memoryService = $memoryService;
        $this->episodicMemoryService = $episodicMemoryService;
        $this->declarativeMemoryService = $declarativeMemoryService;
        $this->contextWindowBudgeter = $contextWindowBudgeter ?? new ContextWindowBudgeter();
        $this->conversationCondenser = $conversationCondenser;
        $this->toolResultCondenser = $toolResultCondenser;
        $this->preferenceInjector = $preferenceInjector ?? new PreferenceInjector();
        $this->autoMemoryRetriever = $autoMemoryRetriever;
        $this->metricsRecorder = $metricsRecorder;
        $this->runTraceRecorder = $runTraceRecorder;
        $this->agentDefinitionResolver = $agentDefinitionResolver ?? new ConversationAgentDefinitionResolver(new AgentDefinitionParser());
        $this->effectiveBoundResolver = $effectiveBoundResolver ?? new EffectiveBoundResolver(new AgentHelperQuery(new AgentQuery(new AgentDefinitionParser()), new AgentDefinitionParser()));
        $this->taskWorkspaceQuery = $taskWorkspaceQuery ?? new TaskWorkspaceQuery(new ManagedTaskQuery());
        $this->runTraceQuery = $runTraceQuery ?? new RunTraceQuery();
        $this->ownerScopedResultFilter = $ownerScopedResultFilter ?? new OwnerScopedResultFilter();
        $this->gitOperationInspector = $gitOperationInspector ?? new GitOperationInspector();
    }

    /**
     * Run a checkpoint or lease write. A checkpoint write cannot happen
     * inside a transaction, so when this service runs inside one the write
     * is a no-op. In production these paths never run inside a transaction
     * (a queue job or request, transactionLevel 0), so the write runs; the
     * only in-transaction callers are a test's RefreshDatabase wrapping
     * transaction, for which the checkpoint is a no-op — those are
     * pre-checkpoint tests that never assert checkpoint state. (Deferring to
     * afterCommit does not work here: RefreshDatabase's transaction manager
     * runs an afterCommit callback immediately when only its own wrapping
     * transaction is open, so the write would still throw.)
     */
    private function checkpoint(callable $write): void
    {
        if (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
            return;
        }

        $write();
    }

    /**
     * Whether a checkpoint/lease write should run now rather than be
     * deferred: false inside a transaction (a test's RefreshDatabase), where
     * the write is a no-op for the test.
     */
    private function checkpointNow(): bool
    {
        return \Illuminate\Support\Facades\DB::transactionLevel() === 0;
    }

    /**
     * Extend the run's lease over the model call about to be made, so a
     * live-but-slow run is never mistaken for dead while the model works.
     * The driver is read back from the run row (C0's openRun() wrote it);
     * a run without a stored driver is treated as a root run.
     */
    private function extendLeaseBeforeModelCall(?string $runId): void
    {
        if ($runId === null) {
            return;
        }

        $value = DB::table('agent_runs')->where('id', $runId)->value('resume_driver');
        $driver = $value === null
            ? ResumeDriver::Root
            : (ResumeDriver::tryFrom((string) $value) ?? ResumeDriver::Root);

        $this->checkpoint(fn () => app(RunCheckpoint::class)->extendForModelCall($runId, $driver));
    }

    /**
     * Cap the task budget's lazy seed at the paused step's position, so
     * the continuation's own approved-call step (finished by the
     * boundary) is not counted as earlier work. Keyed by run id and
     * consumed one-shot by the seed; a no-op when tracing is off (no
     * step row, nothing to cap). Only a conversation with no task has a
     * seed to cap: a cap set for a run whose task already exists would
     * never be consumed, and the ambient Context would carry it into
     * every later log line and queued job.
     */
    private function capBudgetSeedAtPausedStep(Conversation $conversation, ?string $pausedStepId, ?string $runId): void
    {
        if ($pausedStepId === null || $runId === null) {
            return;
        }

        $taskId = $conversation->fresh()?->active_task_budget_id;
        if ($taskId !== null && \ClarionApp\LlmClient\Models\TaskBudget::whereKey($taskId)->exists()) {
            return;
        }

        $position = DB::table('agent_run_steps')->where('id', $pausedStepId)->value('position');
        if ($position !== null) {
            Context::add('resume_seed_step_cap:'.$runId, (int) $position);
        }
    }

    /**
     * Milliseconds a step spent waiting on a human confirmation (FR-004, SC-012).
     *
     * Derived from the `paused_at` stamp written beside the pending confirmation.
     * Pre-`paused_at` messages fall back to the message's own creation time, which
     * is exact on the synchronous path — there the message is created at the pause.
     */
    private function confirmationWaitMs(array $toolData, Message $message): ?int
    {
        if (($toolData['step_id'] ?? null) === null) {
            return null;
        }

        $pausedAt = isset($toolData['paused_at'])
            ? Carbon::parse($toolData['paused_at'])
            : $message->created_at;

        if ($pausedAt === null) {
            return null;
        }

        return max(0, (int) round($pausedAt->diffInMilliseconds(now(), false)));
    }

    /**
     * Store a model turn that paused on one of its tool calls: the assistant
     * message carrying the turn's tool calls, with the pause recorded on it
     * by PausedTurnWriter.
     *
     * @param  array<string, mixed>  $pendingPayload
     */
    private function storePausedTurn(
        Conversation $conversation,
        string $content,
        array $toolCalls,
        PauseKind $kind,
        array $pendingPayload,
        PausedTurnContext $context,
    ): Message {
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $content,
            'role' => 'assistant',
            'user' => $conversation->character,
            'responseTime' => 0,
            'tool_data' => ['tool_calls' => $toolCalls],
        ]);

        app(PausedTurnWriter::class)->pause($message, $kind, $pendingPayload, $context);

        return $message;
    }

    /**
     * Results for delegate_to_helper/assign_part calls after position
     * $pausedIndex that already ran as part of this iteration's parallel
     * burst. They executed before the pause, so they are kept rather than
     * reported as not executed.
     *
     * @return list<array{tool_call_id: string, content: string}>
     */
    private function laterBatchDelegationResults(array $toolCalls, int $pausedIndex, ?array $batchDelegationResults): array
    {
        if ($batchDelegationResults === null) {
            return [];
        }

        $results = [];
        foreach (array_slice(array_values($toolCalls), $pausedIndex + 1) as $call) {
            $id = $call['id'] ?? '';
            if (in_array($call['function']['name'] ?? '', ['delegate_to_helper', 'assign_part'], true)
                && array_key_exists($id, $batchDelegationResults)
            ) {
                $results[] = ['tool_call_id' => $id, 'content' => json_encode($batchDelegationResults[$id])];
            }
        }

        return $results;
    }

    /**
     * The user-initiated funnel: every way a person starts model work goes
     * through here before anything is written or opened.
     *
     * Ordering is the whole contract. The gate has to run before
     * is_processing is set and before a run is opened, because a refusal that
     * happens after either one leaves the conversation wedged with an open
     * run and no path that clears it.
     *
     * @param  string|null  $existingRunId  the run a resumed conversation
     *   arrives already carrying. Passing it means a refusal CLOSES that run
     *   rather than opening a second one.
     */
    private function admitInteractiveWork(
        Conversation $conversation,
        BudgetWorkKind $kind,
        ?string $existingRunId = null,
    ): void {
        // Rate limit first: it is strictly cheaper than the budget check
        // even in its best case (zero database queries when nothing is
        // configured for the user, versus a ceiling-resolution query), and
        // the two limits are orthogonal, so there is no "most restrictive
        // governs" ordering to get backwards — whichever throws first is
        // what the caller sees.
        //
        // Skipped entirely, rather than passed as null, when the
        // conversation has no owning user: RateLimitGate::admit() takes a
        // non-nullable $userId, unlike BudgetGate::admit(), because there is
        // no installation-wide axis for a rate limit to fall back to — a
        // conversation with no owning user has no user whose allowance
        // could be consumed.
        $rateLimitDecision = null;
        if ($conversation->user_id !== null) {
            $rateLimitDecision = app(RateLimitGate::class)->admit(
                (string) $conversation->user_id,
                $kind,
                $conversation->id,
            );
        }

        $budgetDecision = app(BudgetGate::class)->admit(
            $conversation->user_id === null ? null : (string) $conversation->user_id,
            $kind,
            $conversation->id,
            null,
            $existingRunId,
        );

        // The one call site DegradationGate::evaluate() is ever reached
        // from (085-graceful-degradation, research.md D1) — immediately
        // after both admits above have already succeeded, so this can
        // never itself refuse the request (FR-003/SC-005 hold by
        // construction, not by a check this call performs). The decision
        // is stored on the gate's own scoped instance for
        // RunTraceRecorder::openRun()'s linkRun() call to read back a few
        // lines later in this same request/job.
        app(DegradationGate::class)->evaluate(
            $conversation->user_id === null ? null : (string) $conversation->user_id,
            $conversation->id,
            $rateLimitDecision ?? RateLimitDecision::noLimitConfigured(),
            $budgetDecision,
        );
    }

    /**
     * Admit a conversation being resumed after a confirmation pause, and
     * leave nothing behind if it is refused.
     *
     * Both halves of the cleanup are required and neither is optional:
     * is_processing is cleared so the conversation is usable again — exactly
     * as the "confirmation has expired" branch a few lines below already does
     * — and the inherited run id is handed to the gate so the refusal closes
     * that run stopped_early instead of opening a second one. Without them a
     * ceiling crossed during a human's pause leaves the conversation
     * permanently flagged as processing, with a run only the abandonment
     * sweep will ever close.
     */
    private function admitResumedWork(Conversation $conversation, ?string $runId): void
    {
        try {
            $this->admitInteractiveWork($conversation, BudgetWorkKind::Resumed, $runId);
        } catch (BudgetExceededException $e) {
            $conversation->update(['is_processing' => false]);

            throw $e;
        } catch (RateLimitExceededException $e) {
            // Identical cleanup, second exception type: a rate-limit
            // refusal during a resumed conversation must leave it usable
            // again, exactly as a spending-ceiling refusal already does.
            // Unlike BudgetExceededException, this writes no run record of
            // its own — the run the conversation inherited is left open
            // rather than closed as stopped_early, since a rate limit has
            // no operator-visible run record to close.
            $conversation->update(['is_processing' => false]);

            throw $e;
        }
    }

    public function start(
        Conversation $conversation,
        int $iteration = 1,
        ?string $runId = null,
        ?string $triggerMessageId = null,
        ?StatedCeilings $stated = null,
        bool $resumed = false,
    ): void {
        $previousTaskBudgetId = Context::get('task_budget_id');

        try {
            $this->startIteration($conversation, $iteration, $runId, $triggerMessageId, $stated, $resumed);
        } finally {
            $this->restoreTaskBudgetContext($previousTaskBudgetId);
        }
    }

    private function startIteration(
        Conversation $conversation,
        int $iteration,
        ?string $runId,
        ?string $triggerMessageId,
        ?StatedCeilings $stated,
        bool $resumed = false,
    ): void {
        // A new request begins only here: with tracing disabled every
        // streamed iteration passes a null run id, so that alone is not the
        // signal.
        $newRequest = $iteration === 1 && $runId === null;

        // Gated only when this call MINTS a run. The condition is load-bearing
        // in both directions, and both mistakes look reasonable in review:
        //
        //  - AgentLoopStreamHandler re-enters start($conversation,
        //    $iteration + 1, $this->runId) on every streaming iteration with
        //    the run id carried forward, so a non-null $runId *is* the
        //    "already executing" signal. Gating unconditionally would abandon
        //    a response the user is already reading, which the spec calls out
        //    as worse than no enforcement at all.
        //  - Dropping the gate entirely would let the streamed entry path walk
        //    straight past the ceiling, since a new run is exactly what a new
        //    request mints.
        if ($runId === null) {
            $this->admitInteractiveWork($conversation, BudgetWorkKind::Interactive);

            // Revocation check (096-agent-sharing, research.md D5) — same
            // reasoning as run()'s own entry. start() is void/streamed, so
            // the close-out happens directly and this method simply returns
            // without dispatching a stream request for a turn that never
            // begins.
            if ($this->checkSharedAgentAccessRevoked($conversation) !== null) {
                return;
            }

            // Automatic routing (102-router-pattern, US1, research.md D2) —
            // a no-op unless this is genuinely the conversation's first
            // turn and no agent is already bound.
            $this->attemptInitialRouting($conversation, Message::find($triggerMessageId)?->content ?? '');
            $this->ensureSpecialistAvailable($conversation);
        }

        // A run that began before this version was deployed reaches a
        // later step with no checkpoint: it is adopted at this boundary and
        // its lease handed on, as a run checkpointed from its start would be.
        if ($runId !== null && $iteration > 1 && $this->checkpointNow()
            && app(LegacyRunAssessment::class)->adoptAtBoundary($runId)) {
            try {
                app(RunLease::class)->handOff($runId);
            } catch (LeaseLost) {
                // Another process took the adopted run over.
            }
        }

        // The user is engaging again, so this session is live: clear any end
        // marker set by the idle sweep, making the session eligible to end
        // (and be captured) again once it next goes quiet. A resumed run's
        // continuation is not the user engaging, so it leaves the marker.
        $conversation->update($resumed ? ['is_processing' => true] : ['is_processing' => true, 'ended_at' => null]);

        // Open or continue a run trace. A null $runId mints a new run (contracts §3.3).
        if ($this->runTraceRecorder !== null) {
            if ($runId === null) {
                $runId = $this->runTraceRecorder->openRun(
                    RunKind::Interactive,
                    (string) $conversation->user_id,
                    $conversation->id,
                    streamed: true,
                    model: $conversation->model,
                    agentId: $conversation->character ?? $conversation->id,
                );
                // Link the trigger message when minting a new run.
                if ($triggerMessageId !== null && $runId !== null) {
                    $this->runTraceRecorder->linkMessage(
                        $runId,
                        $triggerMessageId,
                        RunRelation::Trigger,
                    );
                }
                // C0: the freshly-minted run is checkpointed (stream, driven
                // by root — a plain interactive stream). A continuation
                // iteration carries the run forward and does not re-open it.
                if ($runId !== null) {
                    $this->checkpoint(fn () => app(RunCheckpoint::class)->openRun($runId, ResumeMode::Stream, ResumeDriver::Root, []));
                    // The model call is the stream job's, and the job's claim
                    // needs the lease this request just took when it opened
                    // the run: hand it off now. The hand-off mints the
                    // dispatch id the job will carry.
                    if ($this->checkpointNow()) {
                        try {
                            app(RunLease::class)->handOff($runId);
                        } catch (LeaseLost) {
                            // Run tracing wrote no lease for this run.
                        }
                    }
                }
            }
        }

        if ($newRequest) {
            app(TaskBudgetService::class)->forNewRun($conversation, $stated, false, $runId);
        }
        $this->enterTaskBudgetContext($conversation);

        // Cancellation: a cancelled run
        // closes stopped_early here, before the budget gate, with no
        // further model call or tool. The step is not open yet at this
        // point (a fresh stream iteration), so only the run is closed.
        if ($this->cancelCauseFor($runId) !== null) {
            $this->closeCancelledRun($conversation, $runId, null);
            return;
        }

        // The task budget claims this iteration's model call before it is
        // dispatched.
        $budgetDecision = app(TaskBudgetGate::class)->beforeStep($conversation, $runId);
        if ($budgetDecision->isStop()) {
            $this->stopAtTaskBudget($conversation, $budgetDecision, $runId, null, $iteration, 'stream');

            return;
        }

        // Resolved once per dispatch, before buildToolsPayload()/
        // applyContextWindowTrim() are called (085-graceful-degradation,
        // tasks.md T001 point 1) — never re-evaluated inside this method,
        // so the whole response uses one frozen decision (FR-006/SC-003).
        $decision = app(DegradationGate::class)->forRun($runId);

        $tools = $this->buildToolsPayload($decision->withheldTools, $conversation);
        $formattedTools = $this->formatTools($conversation, $tools);
        $rawMessages = $this->buildMessagesPayload($conversation, $runId);

        // Measure context window trim timing for retroactive action recording.
        $reshapeTuple = null;
        if ($this->runTraceRecorder !== null) {
            $trimStartedAt = new \DateTimeImmutable();
            $trimmed = $this->applyContextWindowTrim($conversation, $rawMessages, null, $decision);
            $trimEndedAt = new \DateTimeImmutable();
            $reshapeTuple = [
                'started_at' => $trimStartedAt,
                'ended_at' => $trimEndedAt,
            ];
        } else {
            $trimmed = $this->applyContextWindowTrim($conversation, $rawMessages, null, $decision);
        }

        $formatted = $this->formatMessages($conversation, $trimmed);

        $this->dispatchStreamRequest($conversation, $formatted['messages'], $formattedTools, $iteration, $formatted['system'], null, $runId, $reshapeTuple, $decision->effectiveModel, $decision->effectiveServerId);
    }

    public function resume(Conversation $conversation, Message $message, bool $approved, bool $decisionRecorded = false): void
    {
        $toolData = $message->tool_data;
        $pending = $toolData['pending_confirmation'] ?? null;
        $runId = $toolData['run_id'] ?? null;

        // A confirmation pause is a person deciding, not work executing, and
        // the ceiling can be crossed during it — so resuming is new model work
        // as far as enforcement is concerned, whether the call was approved or
        // declined (declining still continues the loop, telling the model what
        // happened). The cleanup either side of the throw is what run()/start()
        // do not need: this method is entered with is_processing already true
        // and a run already open, so "gate before anything is set" is not
        // available to it. Mirrors the expired-confirmation branch just below.
        //
        // The shared prologue also re-checks shared-agent revocation (a run/
        // step is already open at this point, so a refusal closes it in
        // place) and re-runs routing/specialist fallback. This is the
        // production confirmation-continuation path
        // (ConversationController::confirmApiCall() calls resume()), so
        // omitting those would let a confirmation approved after its bound
        // specialist was deactivated during the pending window keep
        // answering under the deactivated agent's identity.
        if ($this->resumePrologue($conversation, $runId, $toolData['step_id'] ?? null) !== null) {
            return;
        }

        if (!$pending) {
            throw new \RuntimeException('No pending confirmation found on this message.');
        }

        // A decision recorded before an interruption is carried out by the
        // resume that holds the run: its timeout is not re-checked
        // and the run is not claimed again.
        if (!$decisionRecorded) {
            // Check for expiration
            $expiresAt = Carbon::parse($pending['expires_at']);
            if ($expiresAt->isPast()) {
                $conversation->update(['is_processing' => false]);
                throw new \RuntimeException('Confirmation has expired.');
            }

            // The continuation runs under a fresh claim: mint the next
            // dispatch id while the run is paused, then claim the lease. A
            // lost claim means another resumer already took the run; return
            // as if the confirmation were already consumed. With run
            // tracing off there is no run row to claim — the continuation
            // simply runs.
            if ($runId !== null && $this->checkpointNow()) {
                $dispatch = app(RunLease::class)->mintDispatch($runId, ['paused']);
                if ($dispatch !== null) {
                    $claim = app(RunLease::class)->claim($runId, $dispatch);
                    if (!$claim->won) {
                        if ($claim->reason === 'cancelled') {
                            app(RunResumer::class)->refuseIfCancelled($runId);
                        }

                        return;
                    }

                    $this->recordConfirmationDecision($message, $approved);
                    app(FaultInjector::class)->reach('during_pause_resume');
                }
            }
        }

        $toolCallId = PausedTurnWriter::pausedToolCallId($toolData);
        $iteration = ($toolData['iteration'] ?? 1) + 1;

        // 112-coding-agent (US1, data-model.md §6): only ever set by the
        // default execute_operation/api_call pause branch in
        // AgentLoopStreamHandler (which now stores it alongside run_id/
        // step_id). Used narrowly below to resolve the coding-workspace
        // ToolInvocation action this confirmation paused, so the
        // run-trace change-report fallback has a real path/operationId to
        // read back once the call is approved and executed.
        $inboundActionId = $toolData['action_id'] ?? null;

        $this->capBudgetSeedAtPausedStep($conversation, $toolData['step_id'] ?? null, $runId);
        $this->closePausedStreamStep($toolData, $message);

        // The approved call runs in its own step: open it (C1), record the
        // model response (C2) so the call starts not_started, and open its
        // tool action. A kill between C2 and the start marker leaves the
        // call not_started, so a resume neither repeats it blindly nor
        // assumes it did not happen.
        $approvedCall = null;
        $stepRef = null;
        $approvedActionId = null;
        if ($approved) {
            foreach ($toolData['tool_calls'] ?? [] as $call) {
                if (($call['id'] ?? null) === $toolCallId) {
                    $approvedCall = $call;

                    break;
                }
            }
        }
        if ($approved && $approvedCall !== null && $runId !== null && $this->runTraceRecorder !== null) {
            $approvedStepId = $this->runTraceRecorder->openStep($runId, null, (string) Str::uuid());
            if ($approvedStepId !== null) {
                $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $approvedStepId, $iteration));
                $this->checkpoint(fn () => app(RunCheckpoint::class)->recordModelResponse($approvedStepId, '', [$approvedCall]));
                $stepRef = new StepRef($runId, $approvedStepId, $iteration);
                $approvedActionId = $this->runTraceRecorder->openAction(
                    $approvedStepId,
                    ActionType::ToolInvocation,
                    $pending['tool_name'] ?? 'execute_operation',
                    null,
                    null,
                    $toolCallId,
                );
            }
        }

        $confirmationType = $pending['confirmation_type'] ?? 'api_call';

        // 112-coding-agent (US1, data-model.md §6): see resumeSync()'s
        // identical tracking variable, immediately above the same
        // relative point in that sibling method — a chain-check rejection
        // below (approved by the user, but blocked by a since-narrowed
        // ancestor permission) must never be recorded as an executed
        // change either.
        $apiCallExecuted = false;

        // The approved call's execution, extracted so the funnel can
        // bracket it (C3 before, C4 after). It sets $resultContent and
        // $pausedResult (and $apiCallExecuted) as side effects; the
        // funnel's start marker is written before it runs and the
        // completion marker after.
        $executeApproved = function () use (&$resultContent, &$pausedResult, &$apiCallExecuted, $pending, $confirmationType, $conversation, $toolCallId) {
            if ($confirmationType === 'declarative_memory') {
                // Route declarative_memory proposals to applyAgentWrite with confirmation
                $type = $pending['type'] ?? '';
                $content = $pending['content'] ?? '';
                $existingId = $pending['existingId'] ?? null;

                if ($this->declarativeMemoryService !== null && $type && $content) {
                    $entry = $this->declarativeMemoryService->applyAgentWrite(
                        $conversation->user_id,
                        $type,
                        $content,
                        true,
                        $existingId
                    );
                    $resultContent = json_encode([
                        'id' => $entry->id,
                        'type' => $entry->type,
                        'content' => $entry->content,
                        'source' => $entry->source,
                        'created' => true,
                    ]);
                } else {
                    $resultContent = json_encode(['error' => 'Declarative memory service not available']);
                }

                $condensed = $this->condenseToolResult($resultContent, $conversation->id, 'declarative_memory');
                $pausedResult = ['tool_call_id' => $toolCallId, 'content' => $condensed['content']] + array_filter($condensed, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed']), ARRAY_FILTER_USE_KEY);
            } elseif ($confirmationType === 'scope_surface') {
                // Approving the aggregate scope acknowledgment never
                // itself writes or deletes the file that triggered it —
                // scope-surfacing is additive, never a replacement for the
                // per-file gate. The tool result tells the model the scope
                // was confirmed so it reissues that same file's operation,
                // which this time reaches its own ordinary api_call
                // confirmation (scopeSurfaceStateForRun() below is now
                // marked surfaced for this run, via the action content
                // this branch closes $inboundActionId with).
                $resultContent = json_encode([
                    'scope_confirmed' => true,
                    'files_touched_so_far' => $pending['files_touched_so_far'] ?? [],
                    'would_add' => $pending['would_add'] ?? null,
                    'message' => 'Scope confirmed. Reissue the file operation to proceed with its own confirmation.',
                ]);

                $condensed = $this->condenseToolResult($resultContent, $conversation->id, 'execute_api_call');
                $pausedResult = ['tool_call_id' => $toolCallId, 'content' => $condensed['content']] + array_filter($condensed, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed']), ARRAY_FILTER_USE_KEY);
            } elseif ($confirmationType === 'external_tool') {
                // 116-mcp-client-support (Foundational, research.md D6):
                // re-resolved from the local cache by operationId rather
                // than trusted from whatever the pause itself carried --
                // the same "never trust a value that sat pending" posture
                // the ancestor-chain re-check just below (the default
                // branch) already applies for a built-in operation. A miss
                // here (the tool vanished from its server, or the server
                // itself did, during the pending window) fails cleanly and
                // locally, the identical wording handleExecuteOperation()
                // already returns for a syntactically-external id with no
                // matching row.
                $externalTool = \ClarionApp\LlmClient\Models\McpClientTool::findBySyntheticId($pending['operationId'] ?? '');
                $externalServer = $externalTool?->server;

                if ($externalTool === null || $externalServer === null) {
                    $resultContent = json_encode([
                        'error' => 'This tool is no longer offered by its server. Search again for a current capability.',
                    ]);
                } else {
                    $resultContent = json_encode(app(McpClientToolExecutor::class)->execute($externalServer, $externalTool, $pending['arguments'] ?? []));
                    $apiCallExecuted = true;
                }

                $condensed = $this->condenseToolResult($resultContent, $conversation->id, 'execute_api_call');
                $pausedResult = ['tool_call_id' => $toolCallId, 'content' => $condensed['content']] + array_filter($condensed, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed']), ARRAY_FILTER_USE_KEY);
            } else {
                // Re-check the ancestor-chain bound at the moment of
                // execution (100-subagent-tool-restrictions, FR-004/
                // FR-005/FR-006) rather than trusting the bound that held
                // when the confirmation was first requested: a
                // confirmation can sit pending for up to
                // confirmation_timeout (default 300s), during which a
                // parent's permissions may have been narrowed. Unlike
                // handleExecuteOperation(), this method never routes
                // through it at all when resuming, so without this check
                // an already-approved, now-out-of-bounds helper call
                // would execute with zero live re-validation.
                $chain = $this->effectiveBoundResolver->check($conversation, $pending['operationId']);

                if (!$chain['allowed']) {
                    $resultContent = json_encode([
                        'error' => "Operation not permitted: ancestor agent \"{$chain['blocking_agent_name']}\" ({$chain['levels_up']} level(s) up in this delegation chain) does not permit \"{$pending['operationId']}\".",
                    ]);
                } else {
                    // Execute the confirmed API operation
                    $resultContent = $this->executeApiCall(
                        $pending['operationId'],
                        $pending['method'],
                        $pending['path'],
                        $pending['arguments'] ?? [],
                        $conversation
                    );
                    $apiCallExecuted = true;
                }

                $condensed = $this->condenseToolResult($resultContent, $conversation->id, 'execute_api_call');
                $pausedResult = ['tool_call_id' => $toolCallId, 'content' => $condensed['content']] + array_filter($condensed, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed']), ARRAY_FILTER_USE_KEY);
            }

            return $resultContent;
        };

        if ($approved) {
            if ($stepRef !== null) {
                app(CheckpointedToolExecutor::class)->execute($stepRef, $approvedCall, $executeApproved, $approvedActionId, $conversation);
                app(CheckpointedToolExecutor::class)->recordCompleted($stepRef, $toolCallId, json_decode($resultContent, true));
                // C5: the approved call's step is committed, naming the paused
                // message that holds its result (the continuation opens its own
                // step in the epilogue), then closed — the approved step is a
                // standalone step holding the approved call, distinct from the
                // step the continuation opens; leaving it open after the
                // commit would leave a second in_progress step beside the one
                // the pause sits on.
                $this->checkpoint(fn () => app(RunCheckpoint::class)->commitStep($runId, $stepRef->stepId, (string) $message->id));
                $this->runTraceRecorder->closeStep($stepRef->stepId, RunEndState::Completed);
                if ($this->runTraceRecorder !== null && $approvedActionId !== null) {
                    $this->runTraceRecorder->closeAction($approvedActionId, ActionOutcome::Success);
                }
            } else {
                $executeApproved();
            }
        } else {
            $pausedResult = ['tool_call_id' => $toolCallId, 'content' => 'User cancelled this operation.'];

            $this->recordDeclinedCommandExecution($pending, $conversation);
        }

        // 112-coding-agent (US1, data-model.md §6): resolve the inbound
        // coding-workspace ToolInvocation action this confirmation paused
        // — scoped narrowly to the two mutation operationIds so every
        // other confirmed operation's behavior on this (streaming,
        // production) path is completely unchanged; $inboundActionId is
        // only ever non-null for the api_call branch AgentLoopStreamHandler
        // now stamps it on. Mirrors resumeSync()'s own resolution of its
        // inbound action, immediately above the same relative point in
        // that sibling method.
        if ($this->runTraceRecorder !== null && $inboundActionId !== null
            && in_array($pending['operationId'] ?? '', [
                self::CODING_WORKSPACE_WRITE_FILE_OPERATION_ID,
                self::CODING_WORKSPACE_DELETE_FILE_OPERATION_ID,
            ], true)
        ) {
            if ($approved) {
                // An approved scope_surface confirmation is closed with a
                // distinct content shape ({confirmation_type, approved})
                // rather than the ordinary {operationId, path} change
                // shape, so RunTraceQuery::scopeSurfaceStateForRun() can
                // tell "this run already had its aggregate scope approved"
                // apart from "this run has a confirmed file change" — the
                // file itself was never written by this approval (no
                // executeApiCall() call above), so recording it as a
                // change would be wrong.
                $content = $confirmationType === 'scope_surface'
                    ? json_encode(['confirmation_type' => 'scope_surface', 'approved' => true])
                    : ($apiCallExecuted ? $this->codingWorkspaceChangeActionContent($pending['operationId'], $pending['arguments'] ?? []) : null);

                $this->runTraceRecorder->closeAction(
                    $inboundActionId,
                    ActionOutcome::Success,
                    null,
                    $content,
                );
            } else {
                $this->runTraceRecorder->closeAction(
                    $inboundActionId,
                    ActionOutcome::Failure,
                    'User declined',
                );
            }
        }

        $this->resumeStreamEpilogue($conversation, $message, $runId, $iteration, $pausedResult);
    }

    /**
     * The part of resuming a paused turn every pause kind shares, run before
     * the kind computes the paused call's result: re-admission (the pause is
     * a person deciding, and a ceiling can be crossed meanwhile), the shared-
     * agent revocation check, and routing/specialist fallback.
     *
     * Returns the stop array when access to a shared agent was revoked (the
     * open run/step are already closed), otherwise null.
     */
    private function resumePrologue(Conversation $conversation, ?string $runId, ?string $pausedStepId): ?array
    {
        $this->admitResumedWork($conversation, $runId);

        // Revocation check: a run/step is
        // already open at this point (the original turn's), so a refusal
        // closes it in place rather than minting a new one.
        if (($revokedStop = $this->checkSharedAgentAccessRevoked($conversation, $runId, $pausedStepId)) !== null) {
            return $revokedStop;
        }

        // Automatic routing / unavailability fallback.
        // attemptInitialRouting() is a no-op in
        // the overwhelming majority of cases (a pause implies a prior turn
        // already bound the conversation), but is included for the same
        // defensive-symmetry reason checkSharedAgentAccessRevoked() is
        // present at every entry point.
        $this->attemptInitialRouting(
            $conversation,
            Message::where('conversation_id', $conversation->id)->where('role', 'user')->first()?->content ?? '',
        );
        $this->ensureSpecialistAvailable($conversation);

        return null;
    }

    /**
     * Close the step that spanned a streamed pause, recording the human wait
     * portion. The continuation's own step is opened by
     * dispatchStreamRequest(), so the streamed path records the same shape
     * the synchronous path does.
     */
    private function closePausedStreamStep(array $toolData, Message $message): void
    {
        $pendingStepId = $toolData['step_id'] ?? null;
        if ($this->runTraceRecorder !== null && $pendingStepId !== null) {
            $this->runTraceRecorder->closeStep(
                $pendingStepId,
                RunEndState::Completed,
                null,
                $this->confirmationWaitMs($toolData, $message),
            );
        }
    }

    /**
     * Finish resuming a streamed pause: answer the paused call (keeping every
     * result recorded at the pause), then rebuild the payload from the stored
     * conversation and dispatch the next streamed request.
     *
     * @param  array{content: string}  $pausedResult  the paused call's result,
     *   plus any condensation metadata to store beside it
     */
    private function resumeStreamEpilogue(Conversation $conversation, Message $message, ?string $runId, int $iteration, array $pausedResult): void
    {
        app(PausedTurnWriter::class)->consume(
            $message,
            (string) $pausedResult['content'],
            array_diff_key($pausedResult, ['tool_call_id' => true, 'content' => true]),
        );

        $this->dispatchResumedStream($conversation, $runId, $iteration);
    }

    /**
     * Continue a streamed run whose question was resolved.
     *
     * QuestionResumer has already answered the paused `ask_user` call with
     * $resolution's outcome (in the same transaction that claimed the
     * resume), so this runs the shared resume prologue, closes the step that
     * spanned the wait, and dispatches the next streamed request from the
     * stored conversation.
     */
    public function resumeQuestion(Conversation $conversation, Message $message, QuestionResolution $resolution): void
    {
        if (!$resolution->state->continuesRun()) {
            throw new \LogicException("A question resolved as {$resolution->state->value} does not continue its run.");
        }

        $toolData = is_array($message->tool_data) ? $message->tool_data : [];
        $runId = $toolData['run_id'] ?? null;

        if ($this->resumePrologue($conversation, $runId, $toolData['step_id'] ?? null) !== null) {
            return;
        }

        $this->closePausedStreamStep($toolData, $message);

        $this->dispatchResumedStream($conversation, $runId, ($toolData['iteration'] ?? 1) + 1);
    }

    /** The shared resume prologue, for a task resumed after its ceiling prompt. */
    public function resumeTaskBudgetPrologue(Conversation $conversation, ?string $runId): ?array
    {
        return $this->resumePrologue($conversation, $runId, null);
    }

    /** Continue a streamed task after the user chose to continue at its ceiling. */
    public function resumeAfterTaskBudget(Conversation $conversation, ?string $runId, int $iteration): void
    {
        if ($runId !== null) {
            Context::add('run_id', $runId);
        }
        $this->dispatchResumedStream($conversation, $runId, $iteration);
    }

    /** Continue a synchronous task after the user chose to continue at its ceiling. */
    public function resumeAfterTaskBudgetSync(Conversation $conversation, ?string $runId, int $iteration): array
    {
        $attemptGroupId = (string) Str::uuid();
        $stepId = null;
        if ($runId !== null && $this->runTraceRecorder !== null) {
            Context::add('run_id', $runId);
            // The step the pause opened is closed with the human wait; the
            // resumed iteration runs in a fresh step.
            $this->closePausedStep($runId);
            $stepId = $this->runTraceRecorder->openStep($runId, null, $attemptGroupId);
            // C1: the fresh step is checkpointed open, carrying the resumed
            // iteration.
            if ($stepId !== null) {
                $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $stepId, $iteration));
            }
        }

        return $this->continueSyncAfterPause($conversation, $runId, $stepId, $attemptGroupId, $iteration);
    }

    /**
     * Close the step a ceiling pause left open and paused, recording the
     * human wait it spent paused. The resumed work runs in a fresh step, so
     * the paused step ends here.
     */
    private function closePausedStep(string $runId): void
    {
        if ($this->runTraceRecorder === null) {
            return;
        }

        $paused = DB::table('agent_run_steps')
            ->where('run_id', $runId)
            ->where('checkpoint_state', 'paused')
            ->where('end_state', RunEndState::InProgress->value)
            ->first();

        if ($paused === null) {
            return;
        }

        $this->runTraceRecorder->closeStep($paused->id, RunEndState::Completed, null, $this->pausedStepWaitMs($paused));
    }

    /** The human wait of a paused step, from its start; unknown when it has none. */
    private function pausedStepWaitMs(object $step): ?int
    {
        if ($step->started_at === null) {
            return null;
        }

        return max(0, (int) floor(\Illuminate\Support\Carbon::parse($step->started_at)->diffInMilliseconds(now(), false)));
    }

    /**
     * Rebuild the payload from the stored conversation and dispatch the
     * next streamed request of a resumed run.
     */
    private function dispatchResumedStream(Conversation $conversation, ?string $runId, int $iteration): void
    {
        // Cancellation: a cancelled run
        // closes stopped_early here, before the budget gate, with no
        // further model call or tool. The pause left its step open and
        // paused; it is closed too, so nothing leaks.
        if ($this->cancelCauseFor($runId) !== null) {
            if ($runId !== null) {
                $this->closePausedStep($runId);
            }
            $this->closeCancelledRun($conversation, $runId, null);

            return;
        }

        // The task budget claims the continuation's model call before it is
        // dispatched.
        $budgetDecision = app(TaskBudgetGate::class)->beforeStep($conversation, $runId);
        if ($budgetDecision->isStop()) {
            $this->stopAtTaskBudget($conversation, $budgetDecision, $runId, null, $iteration, 'stream');

            return;
        }

        // The step the pause left open and paused ends here: the resumed
        // iteration runs in a fresh step (the stream funnel opens one per
        // dispatch), mirroring resumeAfterTaskBudgetSync's closePausedStep.
        if ($runId !== null) {
            $this->closePausedStep($runId);
        }

        // Resolved once, before buildToolsPayload()/applyContextWindowTrim()
        // — resuming never
        // mints a run of its own, so this reads back whatever the original
        // start()/run() dispatch decided.
        $decision = app(DegradationGate::class)->forRun($runId);

        $tools = $this->buildToolsPayload($decision->withheldTools, $conversation);
        $formattedTools = $this->formatTools($conversation, $tools);
        $rawMessages = $this->buildMessagesPayload($conversation, $runId);

        // Measure context window trim timing for retroactive action recording.
        $reshapeTuple = null;
        if ($this->runTraceRecorder !== null) {
            $trimStartedAt = new \DateTimeImmutable();
            $trimmed = $this->applyContextWindowTrim($conversation, $rawMessages, null, $decision);
            $trimEndedAt = new \DateTimeImmutable();
            $reshapeTuple = [
                'started_at' => $trimStartedAt,
                'ended_at' => $trimEndedAt,
            ];
        } else {
            $trimmed = $this->applyContextWindowTrim($conversation, $rawMessages, null, $decision);
        }

        $formatted = $this->formatMessages($conversation, $trimmed);

        // The continuation's model call is the stream job's, and the job's
        // claim needs the lease the resumer took for this continuation (a
        // process that waits for it in the queue is another process): hand
        // it on now, as a stream iteration does, minting the dispatch id the
        // job will carry. A continuation that took no lease has nothing to
        // hand on.
        if ($runId !== null && $this->checkpointNow()) {
            try {
                app(RunLease::class)->handOff($runId);
            } catch (LeaseLost) {
                // This process holds no lease for the run.
            }
        }

        $this->dispatchStreamRequest($conversation, $formatted['messages'], $formattedTools, $iteration, $formatted['system'], null, $runId, $reshapeTuple, $decision->effectiveModel, $decision->effectiveServerId);
    }

    /**
     * The close-out a conversation work ceiling stop performs, shared by
     * every in-loop call site in this class (the tool-call loop and the
     * schema-validation retry branch in run(), and resumeSync()'s own
     * tool-call loop): identical in shape to the existing max_iterations
     * clean stop each of those methods already reaches at the bottom of
     * its own loop, so a conversation stopped for this reason stays
     * coherent and resumable the exact same way.
     *
     * $toolCalls/$toolResults are empty for the schema-validation retry
     * call site, which has no tool call in flight to answer at all.
     */
    private function stopForConversationWorkCeiling(
        Conversation $conversation,
        ?string $runId,
        ?string $currentStepId,
        array $toolCalls,
        array $toolResults,
        int $iteration,
        ConversationWorkDecision $workDecision,
    ): array {
        $assistantMessage = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $workDecision->reason ?? '',
            'role' => 'assistant',
            'user' => $conversation->character,
            'responseTime' => 0,
            'tool_data' => empty($toolCalls) ? null : [
                'tool_calls' => $toolCalls,
                'tool_results' => $toolResults,
                'iteration' => $iteration,
                'pending_confirmation' => null,
            ],
        ]);

        $conversation->update(['is_processing' => false]);

        if ($this->runTraceRecorder !== null && $runId !== null) {
            if ($currentStepId !== null) {
                $this->runTraceRecorder->closeStep(
                    $currentStepId,
                    RunEndState::StoppedEarly,
                    $workDecision->reason,
                );
            }
            $this->runTraceRecorder->closeRun(
                $runId,
                RunEndState::StoppedEarly,
                $workDecision->reason,
            );
        }

        return [
            'status' => 'stopped',
            'content' => $workDecision->reason,
            'message_id' => $assistantMessage->id,
            'code' => 'conversation_work_ceiling_reached',
        ];
    }

    /**
     * The close-out a withheld-tool refusal performs, shared by every
     * in-loop call site in this class — mirrors
     * stopForConversationWorkCeiling()'s exact shape (085-graceful-
     * degradation, research.md D6): the tool the model attempted is not
     * executed, every not-yet-executed call in the batch already has a
     * synthesized tool_result by the time this is called, and the run
     * closes StoppedEarly with a distinct refusal message/code — a
     * capability the current reduced mode does not offer is refused
     * outright, never silently completed without it (FR-008/FR-009).
     */
    private function stopForWithheldTool(
        Conversation $conversation,
        ?string $runId,
        ?string $currentStepId,
        array $toolCalls,
        array $toolResults,
        int $iteration,
        DegradationDecision $decision,
    ): array {
        $reason = $decision->composeWithheldToolRefusal();

        $assistantMessage = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $reason,
            'role' => 'assistant',
            'user' => $conversation->character,
            'responseTime' => 0,
            'tool_data' => [
                'tool_calls' => $toolCalls,
                'tool_results' => $toolResults,
                'iteration' => $iteration,
                'pending_confirmation' => null,
            ],
        ]);

        $conversation->update(['is_processing' => false]);

        if ($this->runTraceRecorder !== null && $runId !== null) {
            if ($currentStepId !== null) {
                $this->runTraceRecorder->closeStep(
                    $currentStepId,
                    RunEndState::StoppedEarly,
                    $reason,
                );
            }
            $this->runTraceRecorder->closeRun(
                $runId,
                RunEndState::StoppedEarly,
                $reason,
            );
        }

        return [
            'status' => 'stopped',
            'content' => $reason,
            'message_id' => $assistantMessage->id,
            'code' => 'degradation_capability_required',
        ];
    }

    /**
     * Refuse a turn on a shared (not owned) agent whose access grant has
     * been revoked since the conversation began (096-agent-sharing,
     * research.md D5, data-model.md §8, Phase 5/US3).
     *
     * A new, distinct method — never folded into admitInteractiveWork()/
     * admitResumedWork(), both of which stay void and throw-only and are
     * otherwise unmodified by this feature. Called directly from each of
     * run()'s, start()'s, resume()'s and resumeSync()'s own admission
     * points, immediately after whichever of admitInteractiveWork()/
     * admitResumedWork() that call site already reaches. Never throws: a
     * revoked-access refusal for a conversation already underway must be a
     * clean, in-band stop (contracts §5), not an HTTP 4xx/5xx.
     *
     * Only relevant when the conversation's agent is not owned by the
     * conversation's own user — an owned agent (the overwhelmingly common
     * case) or an agent-less conversation returns null immediately without
     * ever touching agent_share_grants.
     *
     * Mirrors stopForWithheldTool()'s exact close-out shape: an assistant
     * Message explaining the withdrawal, is_processing cleared, and
     * ConversationLifecycleService::end() called so the session itself
     * ends. A run/step already open (the resume()/resumeSync() call sites,
     * continuing after a confirmation pause) is closed StoppedEarly in
     * place; a turn refused before any run exists yet (run()'s/start()'s
     * brand-new-turn entry, $runId null) still gets its own run record —
     * minted and immediately closed StoppedEarly — so the refusal is never
     * invisible to the run trace.
     */
    private function checkSharedAgentAccessRevoked(
        Conversation $conversation,
        ?string $runId = null,
        ?string $currentStepId = null,
    ): ?array {
        if ($conversation->agent_id === null) {
            return null;
        }

        $agent = Agent::find($conversation->agent_id);

        if ($agent === null || $agent->user_id === $conversation->user_id) {
            return null;
        }

        if (app(AgentQuery::class)->findAccessibleAgent((string) $conversation->user_id, $conversation->agent_id) !== null) {
            return null;
        }

        $content = 'Access to this agent has been withdrawn by its owner. This conversation has ended.';
        $reason = 'agent_access_revoked: '.$content;

        $assistantMessage = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $content,
            'role' => 'assistant',
            'user' => $conversation->character,
            'responseTime' => 0,
        ]);

        $conversation->update(['is_processing' => false]);

        if ($this->runTraceRecorder !== null) {
            if ($runId === null) {
                $runId = $this->runTraceRecorder->openRun(
                    RunKind::Interactive,
                    (string) $conversation->user_id,
                    $conversation->id,
                    streamed: false,
                    model: $conversation->model,
                    agentId: $conversation->character ?? $conversation->id,
                );
            } elseif ($currentStepId !== null) {
                $this->runTraceRecorder->closeStep(
                    $currentStepId,
                    RunEndState::StoppedEarly,
                    $reason,
                );
            }

            $this->runTraceRecorder->closeRun(
                $runId,
                RunEndState::StoppedEarly,
                $reason,
            );
        }

        app(ConversationLifecycleService::class)->end($conversation);

        return [
            'status' => 'stopped',
            'content' => $content,
            'message_id' => $assistantMessage->id,
            'code' => 'agent_access_revoked',
        ];
    }

    /**
     * Automatic routing to the right specialist for a conversation's very
     * first turn (102-router-pattern, US1, contracts/routing-mechanism.md
     * §2, research.md D2). A no-op unless every precondition holds:
     * $conversation->agent_id is still null, the conversation has a real
     * owner, and exactly one 'role = user' message exists for it (i.e. this
     * genuinely is the first turn, so this never re-evaluates on a later
     * message).
     *
     * Phase 3 wires only RouterService::route()'s steps 1-4 (no
     * default-handler fallback yet — Phase 6's own scope). A decision with
     * an agent binds conversation.agent_id/agent_version_id/routing_reason
     * in one call; a 'none' decision writes nothing, leaving the
     * conversation exactly as unbound as before this method ran.
     */
    private function attemptInitialRouting(Conversation $conversation, string $triggerText): void
    {
        if ($conversation->agent_id !== null || $conversation->user_id === null) {
            return;
        }

        $userMessageCount = Message::where('conversation_id', $conversation->id)
            ->where('role', 'user')
            ->count();

        if ($userMessageCount !== 1) {
            return;
        }

        $decision = app(RouterService::class)->route((string) $conversation->user_id, $triggerText);

        if ($decision->hasAgent()) {
            $conversation->update([
                'agent_id' => $decision->agentId,
                'agent_version_id' => $decision->agentVersionId,
                'routing_reason' => $decision->reason,
            ]);
        }
    }

    /**
     * D7's automatic unavailability fallback (102-router-pattern, US4,
     * contracts/routing-mechanism.md §3): when the conversation's own
     * currently-effective agent (via ConversationHandoff::
     * currentAgentIdentityFor(), which already resolves the latest handoff
     * over the conversation's original agent_id) has since been
     * deactivated, route to a fallback and record it as a new handoff row
     * with reason 'unavailable' — rather than letting a deactivated agent
     * silently keep answering, or the conversation stall.
     *
     * A no-op when the conversation has no real owner, when there is no
     * currently-effective agent identity at all, or when the
     * currently-effective agent is still active (the overwhelming common
     * case, including immediately after attemptInitialRouting() itself
     * binds a fresh — and therefore always active — agent).
     *
     * Excludes every agent already in this conversation's own handoff
     * chain (093's own cycle-prevention query, reused verbatim) plus the
     * now-unavailable agent itself. When the chain is already at its
     * configured max length, this degrades to a no-op rather than writing
     * past the bound (the documented last-resort degrade, research.md D7)
     * — mirroring handleHandoffToAgent()'s own chain-bound check, but
     * silent here since there is no caller-facing tool response to return
     * an error through.
     */
    private function ensureSpecialistAvailable(Conversation $conversation): void
    {
        if ($conversation->user_id === null) {
            return;
        }

        $current = ConversationHandoff::currentAgentIdentityFor($conversation);

        if ($current['agent_id'] === null) {
            return;
        }

        $currentAgent = Agent::find($current['agent_id']);

        if ($currentAgent === null || $currentAgent->is_active !== false) {
            return;
        }

        $chainLength = ConversationHandoff::where('conversation_id', $conversation->id)->count();

        if ($chainLength >= config('llm-client.handoff.max_chain_length', 5)) {
            return;
        }

        $excludeAgentIds = ConversationHandoff::where('conversation_id', $conversation->id)
            ->pluck('to_agent_id')
            ->push($conversation->agent_id)
            ->push($currentAgent->id)
            ->filter()
            ->all();

        $decision = app(RouterService::class)->route(
            (string) $conversation->user_id,
            $this->getLastUserMessage($conversation)?->content ?? '',
            $excludeAgentIds,
        );

        if (!$decision->hasAgent()) {
            return;
        }

        $target = Agent::find($decision->agentId);

        if ($target === null) {
            return;
        }

        $this->writeHandoffRow($conversation, $target, 'unavailable');
    }

    /**
     * Synchronous agent loop execution for external channel integrations.
     * Returns the final response array or a confirmation-required structure.
     *
     * @param Conversation $conversation The conversation context.
     * @param string $message The user message.
     * @param array $options Optional: ['preset' => 'decision', 'preset_params' => [...], 'schema_overrides' => [...], 'schema' => [...], 'retry_on_validation_failure' => bool, 'max_schema_retries' => int]
     */
    public function run(Conversation $conversation, string $message, array $options = []): array
    {
        // The task-budget slot is restored, never cleared, on the way out:
        // a helper's run is nested inside its delegator's, which must keep
        // stamping its own usage with its own task afterwards.
        $previousTaskBudgetId = Context::get('task_budget_id');

        try {
            return $this->runTask($conversation, $message, $options);
        } finally {
            $this->restoreTaskBudgetContext($previousTaskBudgetId);
        }
    }

    private function restoreTaskBudgetContext(?string $previous): void
    {
        if ($previous === null) {
            Context::forget('task_budget_id');
        } else {
            Context::add('task_budget_id', $previous);
        }
    }

    /** Puts the conversation's current task in the context that stamps usage records. */
    private function enterTaskBudgetContext(Conversation $conversation): void
    {
        $taskId = $conversation->active_task_budget_id;
        if ($taskId !== null) {
            Context::add('task_budget_id', $taskId);
        }
    }

    /**
     * What happens when the task budget refuses the next step: a helper
     * stops its own run and hands its delegator a budget-stopped result; a
     * root pauses (or halts) the task.
     *
     * @return array<string, mixed>|null
     */
    private function stopAtTaskBudget(Conversation $conversation, TaskBudgetDecision $decision, ?string $runId, ?string $openStepId, int $nextIteration, string $resumeMode): ?array
    {
        if ((string) $conversation->channel === self::DELEGATION_CHANNEL) {
            $reason = app(TaskBudgetText::class)->ceilingReachedReason();
            if ($this->runTraceRecorder !== null) {
                if ($openStepId !== null) {
                    $this->runTraceRecorder->closeStep($openStepId, RunEndState::StoppedEarly, $reason);
                }
                $this->runTraceRecorder->closeRun($runId, RunEndState::StoppedEarly, $reason);
            }
            $conversation->update(['is_processing' => false]);

            return ['status' => 'error', 'code' => 'task_budget_reached', 'content' => $reason, 'message_id' => null];
        }

        try {
            $task = app(TaskBudgetService::class)->currentFor($conversation);
        } catch (\Throwable $e) {
            $task = null;
        }

        return app(TaskBudgetPauser::class)->pause($conversation, $task, $decision, $runId, $openStepId, $nextIteration, $resumeMode);
    }

    /**
     * The user's decision on a paused confirmation, written to the paused
     * message as soon as the continuation holds the run: a worker dying
     * before it is carried out leaves the decision on record, so the resume
     * applies it once instead of losing it.
     */
    private function recordConfirmationDecision(Message $message, bool $approved): void
    {
        $toolData = $message->tool_data;
        if (!is_array($toolData['pending_confirmation'] ?? null)) {
            return;
        }

        $toolData['pending_confirmation']['decision'] = $approved ? 'approved' : 'declined';
        $message->update(['tool_data' => $toolData]);
    }

    /** The delegation's time bound was reached: the open step and the run stop early. */
    private function stopAtTimeBound(Conversation $conversation, ?string $runId, ?string $currentStepId): array
    {
        $conversation->update(['is_processing' => false]);

        if ($this->runTraceRecorder !== null && $runId !== null) {
            if ($currentStepId !== null) {
                $this->runTraceRecorder->closeStep(
                    $currentStepId,
                    RunEndState::StoppedEarly,
                    'Delegation time bound reached',
                );
            }
            $this->runTraceRecorder->closeRun(
                $runId,
                RunEndState::StoppedEarly,
                'Delegation time bound reached',
            );
        }

        return [
            'status' => 'error',
            'content' => 'Delegation time bound reached',
            'message_id' => null,
            'code' => 'time_ceiling_reached',
        ];
    }

    /**
     * One model call of the synchronous loop, ridden through transient
     * provider failures. A failure the retry scheduler does not take (a
     * rejected request, an untraced or pre-lease run) is rethrown for the
     * caller's own failure path. A root run's failure defers the task
     * (`continuing`: no worker is held and the conversation stays
     * processing); a nested run's failure retries here, after a sleep, with
     * its lease extended past the sleep; an exhausted allowance has already
     * been closed and reported by the scheduler.
     *
     * @param callable(): array $call
     * @param callable(): ?string $openAction opens a fresh model-request action
     * @return array{response: ?array, stop: ?array}
     */
    private function callLlmSyncWithProviderRetry(
        Conversation $conversation,
        ?string $runId,
        ?string $stepId,
        ?string &$actionId,
        mixed $deadlineAt,
        callable $call,
        callable $openAction,
    ): array {
        while (true) {
            try {
                return ['response' => $call(), 'stop' => null];
            } catch (LeaseLost $e) {
                throw $e;
            } catch (\Throwable $e) {
                if ($runId === null || $stepId === null || $this->runTraceRecorder === null || !$this->checkpointNow()
                    || (int) DB::table('agent_runs')->where('id', $runId)->value('checkpoint_version') !== 1) {
                    throw $e;
                }
                $run = AgentRun::find($runId);
                if ($run === null) {
                    throw $e;
                }

                $decision = app(ProviderRetryScheduler::class)->onFailure($run, $stepId, $actionId, $e);

                if ($decision->isLost()) {
                    throw new LeaseLost();
                }
                if ($decision->isExhausted()) {
                    $actionId = null;

                    return ['response' => null, 'stop' => [
                        'status' => 'error',
                        'code' => 'provider_unavailable',
                        'content' => app(TaskResumeText::class)->providerUnavailableReason(),
                        'message_id' => null,
                    ]];
                }
                if ($decision->deferredUntil() !== null) {
                    $actionId = null;

                    return ['response' => null, 'stop' => [
                        'status' => 'continuing',
                        'code' => 'provider_retry',
                        'content' => app(TaskResumeText::class)->continuingText($decision->deferredUntil()),
                        'message_id' => null,
                    ]];
                }
                if ($decision->inlineDelaySeconds() === null) {
                    throw $e;
                }

                // Retry in place. The lease covers the sleep and a base
                // lease after it, so a delegator polling for a dead helper
                // does not take this one over while it waits.
                $seconds = $decision->inlineDelaySeconds();
                $actionId = null;
                app(RunLease::class)->renew($runId, $seconds + (int) config('llm-client.resume.helper_lease_seconds', 30));
                Sleep::sleep($seconds);

                if ($deadlineAt !== null && now()->greaterThanOrEqualTo($deadlineAt)) {
                    return ['response' => null, 'stop' => $this->stopAtTimeBound($conversation, $runId, $stepId)];
                }
                $this->recordStepAttempt($stepId);
                $actionId = $openAction();
                $this->extendLeaseBeforeModelCall($runId);
            }
        }
    }

    private function recordStepAttempt(?string $stepId): void
    {
        $this->runTraceRecorder?->recordStepAttempt($stepId);
    }

    /**
     * The cause that cancelled the run named by $runId, or null when the
     * run may continue. A run whose id is absent, or that no longer
     * exists, is not cancelled here: it was never started on this path.
     */
    private function cancelCauseFor(?string $runId): ?string
    {
        if ($runId === null) {
            return null;
        }
        $run = AgentRun::find($runId);
        if ($run === null) {
            return null;
        }
        return app(RunCancellation::class)->isCancelled($run);
    }

    /**
     * Close a cancelled run at its loop head: `stopped_early` with the
     * cancellation reason, `is_processing = false`, and no further model
     * call or tool. No checkpoint is written: a cancelled run is never
     * resumed, so there is nothing to resume from.
     */
    private function closeCancelledRun(Conversation $conversation, ?string $runId, ?string $openStepId): void
    {
        $reason = app(TaskResumeText::class)->cancelledReason();
        $conversation->update(['is_processing' => false]);

        if ($this->runTraceRecorder !== null && $runId !== null) {
            if ($openStepId !== null) {
                $this->runTraceRecorder->closeStep($openStepId, RunEndState::StoppedEarly, $reason);
            }
            $this->runTraceRecorder->closeRun($runId, RunEndState::StoppedEarly, $reason);
        }
    }

    private function runTask(Conversation $conversation, string $message, array $options = []): array
    {
        // Trigger-fired work (a scheduler run with nobody present) carries
        // its own work kind and run kind throughout this method, never a
        // second, separate code path -- every existing caller that passes
        // no 'unattended' key keeps today's exact behaviour, since the two
        // conditionals below both fall back to the same values they always
        // hard-coded.
        $unattended = (bool) ($options['unattended'] ?? false);

        // First statement, before is_processing is set and before a run is
        // opened: a refusal here has to be a clean no-op, and there is no path
        // that unwinds either of those for work that never started.
        $this->admitInteractiveWork($conversation, $unattended ? BudgetWorkKind::SystemInitiated : BudgetWorkKind::Interactive);

        // Revocation check (096-agent-sharing, research.md D5): a shared
        // agent whose grant has since been revoked refuses the turn here,
        // cleanly, before is_processing is set and before a run is opened —
        // identical reasoning to admitInteractiveWork() just above.
        if (($revokedStop = $this->checkSharedAgentAccessRevoked($conversation)) !== null) {
            return $revokedStop;
        }

        // The user is engaging again, so this session is live: clear any end
        // marker set by the idle sweep, making the session eligible to end
        // (and be captured) again once it next goes quiet.
        $conversation->update(['is_processing' => true, 'ended_at' => null]);

        // Open a run trace record immediately after is_processing update.
        $runId = null;
        if ($this->runTraceRecorder !== null) {
            $runId = $this->runTraceRecorder->openRun(
                $unattended
                    ? \ClarionApp\LlmClient\ValueObjects\RunKind::SystemInitiated
                    : \ClarionApp\LlmClient\ValueObjects\RunKind::Interactive,
                (string) $conversation->user_id,
                $conversation->id,
                streamed: false,
                model: $conversation->model,
                agentId: $conversation->character ?? $conversation->id,
            );
        }

        // C0: the run is checkpointed as soon as it is open — its mode,
        // its driver (the caller's, default root) and its whitelisted
        // options, and this process claims its lease.
        if ($runId !== null) {
            // tryFrom() is the built-in enum method (string|int, non-nullable):
            // a missing driver is resolved to root without passing null to it.
            $resumeDriver = $options['_resume_driver'] ?? null;
            $driver = $resumeDriver === null
                ? ResumeDriver::Root
                : (ResumeDriver::tryFrom($resumeDriver) ?? ResumeDriver::Root);
            $this->checkpoint(fn () => app(RunCheckpoint::class)->openRun($runId, ResumeMode::Sync, $driver, $options));
        }

        // The task this run belongs to: a new one for a new request, the
        // delegator's for a helper.
        $stated = $options['task_budget'] ?? null;
        app(TaskBudgetService::class)->forNewRun($conversation, $stated instanceof StatedCeilings ? $stated : null, $unattended, $runId);
        $this->enterTaskBudgetContext($conversation);

        // Resolved once per dispatch, before buildToolsPayload()/
        // applyContextWindowTrim() are called (085-graceful-degradation,
        // tasks.md T001 point 1) — never re-evaluated inside this method's
        // own loop, so every iteration of this response uses one frozen
        // decision (FR-006/SC-003).
        $decision = app(DegradationGate::class)->forRun($runId);

        // Resolve preset schema if a preset name is specified
        $presetName = $options['preset'] ?? null;
        $presetParams = $options['preset_params'] ?? null;
        $schemaOverrides = $options['schema_overrides'] ?? null;
        $presetSystemPrompt = '';

        if ($presetName && $this->presetRegistry !== null) {
            try {
                $resolvedSchema = $this->presetRegistry->resolveSchema($presetName, $presetParams, $schemaOverrides);
                // If no explicit schema was provided, use the resolved preset schema
                if (empty($options['schema'])) {
                    $options['schema'] = $resolvedSchema;
                }
                // Fetch the preset's system prompt for injection
                $preset = $this->presetRegistry->find($presetName);
                $presetSystemPrompt = $preset->getSystemPrompt();
            } catch (PresetNotFoundException $e) {
                throw new \RuntimeException(sprintf('Structured output preset "%s" not found. %s', $presetName, $e->getMessage()));
            }
        } elseif (!empty($schemaOverrides) && $this->presetRegistry !== null) {
            // schema_overrides without a preset name — treat as error
            throw new \RuntimeException('schema_overrides requires a preset name. Specify "preset" option.');
        }

        // Create the user message
        $userMessage = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $message,
            'role' => 'user',
            'user' => 'User',
            'responseTime' => 0,
        ]);

        // Link the trigger message after it is created (not at openRun).
        if ($this->runTraceRecorder !== null && $runId !== null) {
            $this->runTraceRecorder->linkMessage(
                $runId,
                $userMessage->id,
                RunRelation::Trigger,
            );
        }

        // Automatic routing (102-router-pattern, US1, research.md D2) — a
        // no-op unless this is genuinely the conversation's first turn and
        // no agent is already bound.
        $this->attemptInitialRouting($conversation, $message);
        $this->ensureSpecialistAvailable($conversation);

        // Only an explicit bound limits this run's own iterations; otherwise
        // the task budget is the bound, checked before every model call.
        $maxIterations = $options['max_iterations'] ?? null;
        $deadlineAt = $options['deadline_at'] ?? null;
        $tools = $this->buildToolsPayload($decision->withheldTools, $conversation);
        $formattedTools = $this->formatTools($conversation, $tools);

        $shouldValidate = $this->schemaValidator->shouldValidate($options);
        $retryOnValidationFailure = $options['retry_on_validation_failure'] ?? false;
        $maxSchemaRetries = $options['max_schema_retries'] ?? config('llm-client.schema_validation.max_retries', 2);
        $schemaRetryCount = 0;
        $correctionPromptBuilder = new CorrectionPromptBuilder();

        // Step tracking for run trace — position is a step ordinal, not $iteration.
        // A schema-validation retry consumes an iteration without opening a step.
        $stepOrdinal = 0;
        $currentStepId = null;
        $activeActionId = null;

        // Set once a scheduler-triggered retry sequence exhausts its limit
        // (or a first attempt is never transient) and never cleared again
        // for the rest of this run -- the model still gets its own turn to
        // report what happened (below), exactly like an ordinary failed
        // tool call already does, but the run's own final close uses
        // RunEndState::Failed instead of Completed once this is set,
        // naming the exhausted action, regardless of how the model's own
        // report words the outcome.
        $unrecoverableFailureReason = null;

        return $this->runLoop(new LoopState(
            conversation: $conversation,
            runId: $runId,
            iteration: 1,
            options: $options,
            deadlineAt: $deadlineAt,
            unattended: $unattended,
            maxIterations: $maxIterations,
            decision: $decision,
            formattedTools: $formattedTools,
            shouldValidate: $shouldValidate,
            retryOnValidationFailure: $retryOnValidationFailure,
            maxSchemaRetries: $maxSchemaRetries,
            schemaRetryCount: $schemaRetryCount,
            correctionPromptBuilder: $correctionPromptBuilder,
            presetSystemPrompt: $presetSystemPrompt,
            stepOrdinal: $stepOrdinal,
            currentStepId: $currentStepId,
            activeActionId: $activeActionId,
            unrecoverableFailureReason: $unrecoverableFailureReason,
        ));
    }

    /**
     * Build the LoopState a resumed sync run enters runLoop() with. The plan carries the resume_options (with deadline_at shifted by
     * the gap). A resume that re-enters the open step ($openStepId set) does
     * not claim another budget step for it: the step was claimed when it was
     * first opened. A FinishToolBatch resume carries the recorded model
     * response and the call dispositions.
     */
    public function buildResumeLoopState(
        \ClarionApp\LlmClient\ValueObjects\ResumePlan $plan,
        Conversation $conversation,
        int $iteration,
        ?string $openStepId,
        bool $reclaimedStep,
    ): LoopState {
        $options = $plan->options;
        $decision = app(DegradationGate::class)->forRun($plan->runId);
        $tools = $this->buildToolsPayload($decision->withheldTools, $conversation);
        $formattedTools = $this->formatTools($conversation, $tools);

        $presetName = $options['preset'] ?? null;
        $presetSystemPrompt = '';
        if ($presetName !== null && $this->presetRegistry !== null) {
            try {
                // As a fresh run does: the preset's schema is what the final
                // answer is validated against, unless an explicit one was given.
                $resolvedSchema = $this->presetRegistry->resolveSchema($presetName, $options['preset_params'] ?? null, $options['schema_overrides'] ?? null);
                if (empty($options['schema'])) {
                    $options['schema'] = $resolvedSchema;
                }
                $presetSystemPrompt = $this->presetRegistry->find($presetName)->getSystemPrompt();
            } catch (\Throwable) {
                $presetSystemPrompt = '';
            }
        }

        $finishBatch = $plan->kind === \ClarionApp\LlmClient\ValueObjects\PlanKind::FinishToolBatch;

        return new LoopState(
            conversation: $conversation,
            runId: $plan->runId,
            iteration: $iteration,
            options: $options,
            deadlineAt: $options['deadline_at'] ?? null,
            unattended: (bool) ($options['unattended'] ?? false),
            maxIterations: $options['max_iterations'] ?? null,
            decision: $decision,
            formattedTools: $formattedTools,
            shouldValidate: $this->schemaValidator->shouldValidate($options),
            retryOnValidationFailure: (bool) ($options['retry_on_validation_failure'] ?? false),
            maxSchemaRetries: $options['max_schema_retries'] ?? config('llm-client.schema_validation.max_retries', 2),
            schemaRetryCount: 0,
            correctionPromptBuilder: new CorrectionPromptBuilder(),
            presetSystemPrompt: $presetSystemPrompt,
            stepOrdinal: (int) DB::table('agent_run_steps')->where('run_id', $plan->runId)->max('position'),
            currentStepId: $openStepId,
            activeActionId: null,
            unrecoverableFailureReason: null,
            recordedModelResponse: $finishBatch ? $plan->assistant : null,
            resumedDispositions: $finishBatch ? $plan->dispositions : null,
            reclaimedStep: $reclaimedStep,
        );
    }

    /**
     * The agent loop proper, from the loop head to the end. A fresh run
     * enters from runTask() at iteration 1; a resumed run enters from the
     * resumer at the open step's iteration, with the open step and the
     * checkpointed response already in place.
     *
     * @return array<string, mixed>
     */
    public function runLoop(LoopState $state): array
    {
        $conversation = $state->conversation;
        $runId = $state->runId;
        $options = $state->options;
        $deadlineAt = $state->deadlineAt;
        $unattended = $state->unattended;
        $maxIterations = $state->maxIterations;
        $decision = $state->decision;
        $formattedTools = $state->formattedTools;
        $shouldValidate = $state->shouldValidate;
        $retryOnValidationFailure = $state->retryOnValidationFailure;
        $maxSchemaRetries = $state->maxSchemaRetries;
        $schemaRetryCount = $state->schemaRetryCount;
        $correctionPromptBuilder = $state->correctionPromptBuilder;
        $presetSystemPrompt = $state->presetSystemPrompt;
        $stepOrdinal = $state->stepOrdinal;
        $currentStepId = $state->currentStepId;
        $activeActionId = $state->activeActionId;
        $unrecoverableFailureReason = $state->unrecoverableFailureReason;

        // A resumed run whose model response is already recorded (C2)
        // enters on the open step's iteration: the recorded response is
        // consumed once (the first iteration skips the model call and goes
        // straight to the tool phase, answering each call by its
        // disposition), and the following iterations make fresh model
        // calls. $isResumedIteration is true for that one iteration only.
        $recorded = $state->recordedModelResponse;
        $resumedDispositions = $state->resumedDispositions;
        $isResumedIteration = $recorded !== null;
        // The open step a resume re-enters was claimed when it was first
        // opened; its first iteration here claims nothing more.
        $reclaimedStep = $state->reclaimedStep;

        try {
            // Unattended refuse-and-stop guarantee, checked before the loop
            // opens even its first step: ConversationAgentDefinitionResolver
            // degrades a since-deleted or dangling agent/version binding to
            // null rather than throwing, which is fine for an interactive
            // turn (a live user notices instructions/permissions are
            // missing) but not for a run nobody is watching -- that would
            // otherwise run un-narrowed with no bound instructions at all.
            // Thrown here so it is caught by this same try/catch's
            // UnattendedActionRefusedException handler below; no step or
            // action has been opened yet, so that handler's closeAction()/
            // closeStep() calls are no-ops and only closeRun() does
            // anything.
            if ($unattended && $this->agentDefinitionResolver->effectiveDefinitionFor($conversation) === null) {
                throw new UnattendedActionRefusedException(
                    '(no operation attempted)',
                    'No resolvable agent definition is bound to this conversation; refusing to run unattended.',
                );
            }

            for ($iteration = $state->iteration; $maxIterations === null || $iteration <= $maxIterations; $iteration++) {
                // Delegation time bound (research.md D3): checked before any
                // per-iteration work for this iteration begins, mirroring the
                // max-iterations-exceeded close-out shape below exactly, but
                // with its own distinct end_reason/code.
                if ($deadlineAt !== null && now()->greaterThanOrEqualTo($deadlineAt)) {
                    return $this->stopAtTimeBound($conversation, $runId, $currentStepId);
                }

                // Cancellation: a cancelled
                // run closes stopped_early here, before the budget gate, with
                // no further model call or tool.
                $cancelled = $this->cancelCauseFor($runId);
                if ($cancelled !== null) {
                    $this->closeCancelledRun($conversation, $runId, $currentStepId);
                    return ['status' => 'stopped', 'code' => 'cancelled', 'content' => '', 'message_id' => null];
                }

                // The task budget claims this iteration's model call before
                // anything of it starts (a re-entered open step was claimed
                // already).
                if (!$reclaimedStep) {
                    $budgetDecision = app(TaskBudgetGate::class)->beforeStep($conversation, $runId);
                    if ($budgetDecision->isStop()) {
                        return $this->stopAtTaskBudget($conversation, $budgetDecision, $runId, $currentStepId, $iteration, 'sync')
                            ?? ['status' => 'stopped', 'code' => 'task_budget_reached', 'content' => '', 'message_id' => null];
                    }
                }
                // A repeated model call of an already-claimed step claims
                // nothing, but the task must still be running and under its
                // spend ceiling.
                if ($reclaimedStep && !$isResumedIteration) {
                    $budgetDecision = app(TaskBudgetGate::class)->beforeReclaimedStep($conversation, $runId);
                    if ($budgetDecision->isStop()) {
                        return $this->stopAtTaskBudget($conversation, $budgetDecision, $runId, $currentStepId, $iteration, 'sync')
                            ?? ['status' => 'stopped', 'code' => 'task_budget_reached', 'content' => '', 'message_id' => null];
                    }
                }
                $reclaimedStep = false;

                // Generate attempt group ID for this turn (shared across LLM calls, retries, and tool calls)
                $attemptGroupId = (string) \Illuminate\Support\Str::uuid();

                // Open a step only when no step is currently open for this run.
                if ($this->runTraceRecorder !== null && $runId !== null && $currentStepId === null) {
                    $stepOrdinal++;
                    $currentStepId = $this->runTraceRecorder->openStep(
                        $runId,
                        $stepOrdinal,
                        $attemptGroupId,
                    );
                }

                // C1: the step is checkpointed open, carrying its loop
                // iteration. A resumed iteration's step is already open
                // (its model response is already recorded), so C1 is not
                // repeated — repeating it would reset the checkpoint and
                // lose the recorded calls.
                if ($runId !== null && $currentStepId !== null && !$isResumedIteration) {
                    $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $currentStepId, $iteration));
                }

                // A resumed run whose model response is already recorded
                // (C2) skips the model call and uses the recorded response,
                // going straight to the tool phase. C2 is not repeated (the
                // response is already in the checkpoint). The recorded
                // response is consumed by this one iteration only: the
                // following iterations make fresh model calls.
                if ($isResumedIteration) {
                    $content = $recorded['content'] ?? '';
                    $toolCalls = $recorded['tool_calls'] ?? [];
                } else {
                $rawMessages = $this->buildMessagesPayload($conversation, $runId);

                // Site 3: ContextReshape around applyContextWindowTrim in run().
                $activeActionId = null;
                if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                    $activeActionId = $this->runTraceRecorder->openAction(
                        $currentStepId,
                        ActionType::ContextReshape,
                        'window_trim',
                        $attemptGroupId,
                    );
                }
                $trimmed = $this->applyContextWindowTrim($conversation, $rawMessages, $attemptGroupId, $decision);
                if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                    $this->runTraceRecorder->closeAction($activeActionId, ActionOutcome::Success);
                    $activeActionId = null;
                }

                $formatted = $this->formatMessages($conversation, $trimmed);
                // Inject preset system prompt into the base system prompt if present
                // NOTE: the preset system prompt appended below is covered by the
                // injected_section_reserve in the context_window config budget.
                $systemPrompt = $formatted['system'];
                if ($presetSystemPrompt !== '') {
                    $systemPrompt = $systemPrompt . "\n\n" . $presetSystemPrompt;
                }

                // Site 1: LlmRequest around callLlmSync in run().
                $activeActionId = null;
                $modelName = $conversation->model;
                if ($modelName === null) {
                    $modelName = config('llm-client.providers.' . $conversation->effectiveProviderType->value . '.default_model');
                }
                if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                    $activeActionId = $this->runTraceRecorder->openAction(
                        $currentStepId,
                        ActionType::LlmRequest,
                        $modelName,
                        $attemptGroupId,
                    );
                }
                // Extend the run's lease over the model call that follows,
                // so a live-but-slow run is not mistaken for dead.
                $this->extendLeaseBeforeModelCall($runId);

                $attempt = $this->callLlmSyncWithProviderRetry(
                    $conversation,
                    $runId,
                    $currentStepId,
                    $activeActionId,
                    $deadlineAt,
                    fn () => $this->callLlmSync(
                        $conversation,
                        $formatted['messages'],
                        $formattedTools,
                        $systemPrompt,
                        modelOverride: $decision->effectiveModel,
                        serverIdOverride: $decision->effectiveServerId,
                    ),
                    fn () => $this->runTraceRecorder->openAction($currentStepId, ActionType::LlmRequest, $modelName, $attemptGroupId),
                );
                if ($attempt['stop'] !== null) {
                    return $attempt['stop'];
                }
                $response = $attempt['response'];
                if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                    $this->runTraceRecorder->closeAction($activeActionId, ActionOutcome::Success);
                    $activeActionId = null;
                }

                // Record LLM usage metrics (fire-and-forget, never throws)
                $this->recordUsageMetric($conversation, $attemptGroupId, $response, $formatted['messages']);

                $choice = $response['choices'][0] ?? null;
                if (!$choice) {
                    $conversation->update(['is_processing' => false]);
                    return ['status' => 'error', 'content' => 'No response from LLM', 'message_id' => null];
                }

                $responseMessage = $choice['message'] ?? [];
                $content = $responseMessage['content'] ?? '';
                $toolCalls = $responseMessage['tool_calls'] ?? [];

                // C2: the model response is recorded before any tool runs.
                if ($runId !== null && $currentStepId !== null) {
                    $this->checkpoint(fn () => app(RunCheckpoint::class)->recordModelResponse($currentStepId, $content, $toolCalls));
                }
                app(FaultInjector::class)->reach('after_model_recorded');
                }

                // No tool calls — plain text response
                if (empty($toolCalls)) {
                    // Validate response against schema if configured
                    $validatedContent = null;
                    $validationError = null;

                    if ($shouldValidate && !empty($options['schema'])) {
                        try {
                            $validatedContent = $this->schemaValidator->validate($content, $options['schema']);
                        } catch (SchemaValidationError $e) {
                            $validationError = $e;

                            // Check if we should retry
                            if ($retryOnValidationFailure && $schemaRetryCount < $maxSchemaRetries && !$e->isRetryExhausted()) {
                                // A schema-validation retry is a unit of
                                // agent-initiated work in its own right
                                // (research.md D2) — this branch is reached
                                // only when $toolCalls is empty, so there is
                                // no unanswered tool call to synthesize a
                                // result for; the stop is a plain refusal in
                                // place of the correction-prompt flow below.
                                $workDecision = app(ConversationWorkGate::class)->evaluate($conversation->id);
                                if ($workDecision->isStop()) {
                                    return $this->stopForConversationWorkCeiling(
                                        $conversation,
                                        $runId,
                                        $currentStepId,
                                        [],
                                        [],
                                        $iteration,
                                        $workDecision,
                                    );
                                }

                                $schemaRetryCount++;

                                // Record the retry attempt but keep the step open —
                                // a retried round stays one step (FR-011).
                                if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                                    $this->runTraceRecorder->recordStepAttempt($currentStepId);
                                }

                                // Build correction prompt and inject as user message
                                $correctionPrompt = $correctionPromptBuilder->build(
                                    $e->withRetryInfo($schemaRetryCount, $maxSchemaRetries)
                                );

                                // Create correction message to feed back to LLM
                                Message::create([
                                    'conversation_id' => $conversation->id,
                                    'content' => $correctionPrompt,
                                    'role' => 'user',
                                    'user' => 'system',
                                    'responseTime' => 0,
                                ]);

                                // Continue the loop to retry — step stays open.
                                continue;
                            }

                            // Retry exhausted or disabled — throw the error
                            if ($validationError && $retryOnValidationFailure) {
                                throw $validationError->withRetryInfo($schemaRetryCount, $maxSchemaRetries);
                            }
                            throw $validationError;
                        }
                    }

                    // A response completing under a crossed reduction
                    // threshold is disclosed, never silently returned as if
                    // it were ordinary (085-graceful-degradation, FR-004,
                    // research.md D10) — the disclosure sentence is
                    // prepended to the same $content both the stored
                    // message and the returned array read below, so the
                    // two can never disagree about what the user was told.
                    $degradationBlock = null;
                    if ($decision->outcome === DegradationDecision::OUTCOME_REDUCED) {
                        $disclosure = $decision->composeDisclosure();
                        if ($disclosure !== null) {
                            $content = $disclosure.' '.$content;
                        }
                        $degradationBlock = $decision->toDisclosureArray();
                    }

                    // A routing decision, if any is still undisclosed, is
                    // announced here — after the degradation block and
                    // before the handoff block, so its own prepend happens
                    // first, leaving the handoff prepend (a more recent
                    // event, if any) landing first in the final string
                    // (102-router-pattern, US2, contracts §6's ordering).
                    $routingDisclosure = $this->composeRoutingDisclosure($conversation);
                    if ($routingDisclosure !== null) {
                        $content = $routingDisclosure.' '.$content;
                    }

                    // A handoff, if any is still undisclosed, is announced
                    // here — after the degradation block so it prepends
                    // last, landing first in the final string (093-agent-
                    // handoff, US2, contracts §2's own ordering).
                    $handoffDisclosure = $this->composeHandoffDisclosure($conversation);
                    if ($handoffDisclosure !== null) {
                        $content = $handoffDisclosure.' '.$content;
                    }

                    // A delegation, if any happened during this run, is
                    // announced last of all three prepends -- landing
                    // first in the final string (098-delegation-protocol,
                    // research.md D7), completing the degradation, then
                    // handoff, then delegation stacking order.
                    $delegationDisclosure = $this->composeDelegationDisclosure($runId);
                    if ($delegationDisclosure !== null) {
                        $content = $delegationDisclosure.' '.$content;
                    }

                    app(FaultInjector::class)->reach('before_step_message');
                    $assistantMessage = Message::create([
                        'conversation_id' => $conversation->id,
                        'content' => $content,
                        'role' => 'assistant',
                        'user' => $conversation->character,
                        'responseTime' => 0,
                        'tool_data' => $degradationBlock !== null ? ['degradation' => $degradationBlock] : null,
                    ]);
                    app(FaultInjector::class)->reach('after_step_message');

                    $agentId = $conversation->character ?? $conversation->id;

                    $conversation->update(['is_processing' => false]);

                    // Close the current step and the run. An unrecoverable
                    // scheduler-triggered action failure earlier in this
                    // same run (tracked above, action-record already
                    // reflects it) makes this final close Failed rather
                    // than Completed, regardless of how the model's own
                    // report -- already produced above -- happens to word
                    // the outcome; an ordinary run with no such failure is
                    // unaffected.
                    if ($this->runTraceRecorder !== null && $runId !== null) {
                        $finalEndState = $unrecoverableFailureReason !== null
                            ? RunEndState::Failed
                            : RunEndState::Completed;
                        $finalReason = $unrecoverableFailureReason !== null
                            ? Str::limit($unrecoverableFailureReason, 500)
                            : null;

                        if ($currentStepId !== null) {
                            // C5: the step is committed — naming the assistant
                            // message that holds its reply — before it
                            // closes.
                            $this->checkpoint(fn () => app(RunCheckpoint::class)->commitStep($runId, $currentStepId, $assistantMessage->id));
                            $this->runTraceRecorder->closeStep(
                                $currentStepId,
                                $finalEndState,
                                $finalReason,
                            );
                        }
                        $this->runTraceRecorder->closeRun(
                            $runId,
                            $finalEndState,
                            $finalReason,
                            $assistantMessage->id,
                        );
                    }

                    // Generate title on first exchange
                    if ($conversation->title === null) {
                        $titleRequest = new \ClarionApp\LlmClient\OpenAIGenerateConversationTitleRequest($conversation);
                        $titleRequest->sendGenerateConversationTitle();
                    }

                    return [
                        'status' => 'completed',
                        'content' => $validatedContent !== null ? json_encode($validatedContent) : $content,
                        'validated' => $validatedContent,
                        'message_id' => $assistantMessage->id,
                    ] + ($degradationBlock !== null ? ['degraded' => true, 'degradation' => $degradationBlock] : []);
                }

                // Handle tool calls
                $toolResults = [];
                $pendingConfirmation = null;

                // 101-parallel-subagent-execution (US1, Grounding note item
                // 6 -- Site 2): a 2+ delegate_to_helper burst in this
                // iteration is dispatched together, ahead of the loop below
                // ever reaching any of them. null (0 or 1 such calls) means
                // the existing inline per-call path is completely
                // unaffected. A resumed iteration skips the pre-dispatch:
                // the recorded batch's already-completed delegate calls are
                // reused (never re-dispatched), and its not-started ones
                // run inline below like any other call.
                $batchDelegationResults = $isResumedIteration
                    ? null
                    : $this->resolveDelegateToHelperBatchResults($toolCalls, $conversation, $runId, $currentStepId, $iteration);

                foreach ($toolCalls as $tcIndex => $toolCall) {
                    $toolName = $toolCall['function']['name'] ?? '';
                    $arguments = json_decode($toolCall['function']['arguments'] ?? '{}', true) ?: [];
                    $toolCallId = $toolCall['id'] ?? '';

                    // Checked before every individual tool-call execution,
                    // not just between iterations, so a single LLM turn
                    // requesting a large batch of tool calls can be stopped
                    // mid-batch (research.md D3). Every tool call from this
                    // point on — including the current one — is given a
                    // synthesized tool_result rather than left unanswered,
                    // mirroring the existing declined-confirmation shape.
                    $workDecision = app(ConversationWorkGate::class)->evaluate($conversation->id);
                    if ($workDecision->isStop()) {
                        foreach (array_slice($toolCalls, $tcIndex) as $unexecutedCall) {
                            $toolResults[] = [
                                'tool_call_id' => $unexecutedCall['id'] ?? '',
                                'content' => ConversationWorkDecision::UNEXECUTED_TOOL_RESULT,
                            ];
                        }

                        return $this->stopForConversationWorkCeiling(
                            $conversation,
                            $runId,
                            $currentStepId,
                            $toolCalls,
                            $toolResults,
                            $iteration,
                            $workDecision,
                        );
                    }

                    // Beside, never inside, the ConversationWorkGate check
                    // above (085-graceful-degradation, research.md D6): a
                    // called name found in the governing decision's
                    // withheldTools set stops the entire batch, mirroring
                    // the ceiling stop's own synthesized-tool_result shape,
                    // but with a distinct refusal message and code — this
                    // is a capability the current reduced mode does not
                    // offer, never a ceiling.
                    if (in_array($toolName, $decision->withheldTools, true)) {
                        foreach (array_slice($toolCalls, $tcIndex) as $unexecutedCall) {
                            $toolResults[] = [
                                'tool_call_id' => $unexecutedCall['id'] ?? '',
                                'content' => DegradationDecision::UNEXECUTED_TOOL_RESULT,
                            ];
                        }

                        return $this->stopForWithheldTool(
                            $conversation,
                            $runId,
                            $currentStepId,
                            $toolCalls,
                            $toolResults,
                            $iteration,
                            $decision,
                        );
                    }

                    // A resumed run answers each recorded call by its
                    // disposition: a
                    // completed call reuses its result (never re-run), a
                    // started effectful call is outcome-unknown (its result
                    // was written by the resumer), and only a not-started
                    // or effect-free call falls through to run.
                    $disposition = ($isResumedIteration && $resumedDispositions !== null)
                        ? ($resumedDispositions[$toolCallId] ?? null)
                        : null;
                    if ($disposition !== null) {
                        $kind = $disposition->kind;
                        if ($kind === \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::Reuse) {
                            $entry = $disposition->result;
                            if (!is_array($entry) || !isset($entry['tool_call_id'])) {
                                $entry = ['tool_call_id' => $toolCallId, 'content' => ''];
                            }
                            $toolResults[] = $entry;
                            continue;
                        }
                        if ($kind === \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::OutcomeUnknown
                            || $kind === \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::ResolveDurable) {
                            $label = app(TaskResumeText::class)->actionLabel($toolName, $arguments);
                            $toolResults[] = [
                                'tool_call_id' => $toolCallId,
                                'content' => app(TaskResumeText::class)->outcomeUnknownToolResult($label),
                                'outcome_unknown' => true,
                            ];
                            continue;
                        }
                        // Execute / Rerun: fall through to run the call.
                    }

                    // Site 2: ToolInvocation around executeMetaTool in run().
                    // A scheduler-triggered (unattended) execute_operation
                    // call is dispatched through its own bounded retry
                    // sequence below (dispatchExecuteOperationWithRetry())
                    // rather than this single open/execute/decode pairing
                    // -- every other tool call, and every interactive
                    // execute_operation call, keeps this exact one-shot
                    // shape, byte-for-byte unchanged.
                    $activeActionId = null;
                    // The step the funnel brackets this call in; null when the
                    // run is not checkpointed (the tool still runs, unbracketed).
                    $checkpointStepRef = null;

                    // 101-parallel-subagent-execution (US1, contracts §1):
                    // a delegate_to_helper call that was part of a 2+ burst
                    // this iteration already has its result from the one
                    // delegateBatch() call above -- never re-executed
                    // inline through executeMetaTool()/delegate() a second
                    // time.
                    if (in_array($toolName, ['delegate_to_helper', 'assign_part'], true) && $batchDelegationResults !== null && array_key_exists($toolCallId, $batchDelegationResults)) {
                        if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                            $activeActionId = $this->runTraceRecorder->openAction(
                                $currentStepId,
                                ActionType::ToolInvocation,
                                $toolName,
                                $attemptGroupId,
                            );
                        }
                        $result = json_encode($batchDelegationResults[$toolCallId]);
                        $decoded = json_decode($result, true);
                    } elseif ($unattended && $toolName === 'execute_operation') {
                        // The whole retry sequence is one checkpointed call:
                        // the start marker is written once, before the first
                        // attempt, and the completion marker once, after the
                        // final outcome — so a transient failure that is
                        // retried never re-runs the effect on a resume.
                        if ($runId !== null && $currentStepId !== null) {
                            $checkpointStepRef = new StepRef($runId, $currentStepId, $iteration);
                            // A regular closure, not an arrow function: the
                            // arrow form captures $activeActionId by value,
                            // so the by-reference write inside
                            // dispatchExecuteOperationWithRetry() (which
                            // opens one ToolInvocation action per attempt
                            // and leaves the final one for the loop's own
                            // close block) would land in the closure's
                            // private copy and the outer $activeActionId
                            // would stay null -- the last attempt's action
                            // left permanently unfinished. Capturing it by
                            // reference keeps the loop's close block able
                            // to see the final attempt's action id.
                            $tuple = json_decode(app(CheckpointedToolExecutor::class)->execute(
                                $checkpointStepRef,
                                $toolCall,
                                function () use (&$activeActionId, $arguments, $conversation, $runId, $currentStepId, $options, $toolCallId) {
                                    return json_encode($this->dispatchExecuteOperationWithRetry(
                                        $arguments,
                                        $conversation,
                                        $runId,
                                        $currentStepId,
                                        (int) ($options['retry_limit'] ?? 0),
                                        $activeActionId,
                                        $toolCallId,
                                    ));
                                },
                                null,
                                $conversation,
                            ), true);
                            [$result, $decoded, $dispatchFailureReason] = $tuple;
                        } else {
                            [$result, $decoded, $dispatchFailureReason] = $this->dispatchExecuteOperationWithRetry(
                                $arguments,
                                $conversation,
                                $runId,
                                $currentStepId,
                                (int) ($options['retry_limit'] ?? 0),
                                $activeActionId,
                                $toolCallId,
                            );
                        }

                        // The model still gets its own turn to see this
                        // result and report on it below (FR-012), exactly
                        // like an ordinary failed tool call already does;
                        // only the run's eventual close-reason changes.
                        // The first exhausted action's reason wins if more
                        // than one occurs in the same run.
                        if ($dispatchFailureReason !== null && $unrecoverableFailureReason === null) {
                            $unrecoverableFailureReason = $dispatchFailureReason;
                        }
                    } else {
                        if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                            $activeActionId = $this->runTraceRecorder->openAction(
                                $currentStepId,
                                ActionType::ToolInvocation,
                                $toolName,
                                $attemptGroupId,
                                null,
                                $toolCallId,
                            );
                        }
                        if ($runId !== null && $currentStepId !== null) {
                            $checkpointStepRef = new StepRef($runId, $currentStepId, $iteration);
                            $result = app(CheckpointedToolExecutor::class)->execute(
                                $checkpointStepRef,
                                $toolCall,
                                fn () => $this->executeMetaTool($toolName, $arguments, $conversation, $runId, $unattended),
                                $activeActionId,
                                $conversation,
                            );
                        } else {
                            $result = $this->executeMetaTool($toolName, $arguments, $conversation, $runId, $unattended);
                        }
                        $decoded = json_decode($result, true);
                    }

                    // A valid ask_user call: pause until the user answers. A
                    // refused one gives its refusal as this call's result and
                    // the batch continues.
                    if (is_array($decoded) && !empty($decoded[self::REQUIRES_USER_INPUT])) {
                        $asked = $this->pauseSyncForQuestion(
                            $conversation,
                            $content ?: '',
                            $toolCalls,
                            $decoded,
                            $toolCallId,
                            $activeActionId,
                            array_merge($toolResults, $this->laterBatchDelegationResults($toolCalls, $tcIndex, $batchDelegationResults)),
                            $iteration,
                            $runId,
                            $currentStepId,
                        );

                        if (is_array($asked)) {
                            return $asked;
                        }

                        $result = $asked;
                        $decoded = json_decode($result, true);
                    }

                    if (is_array($decoded) && !empty($decoded['__requires_confirmation'])) {
                        $confirmationType = $decoded['confirmation_type'] ?? 'api_call';

                        if ($confirmationType === 'declarative_memory') {
                            $pendingConfirmation = [
                                'tool_name' => 'propose_declarative_memory',
                                'confirmation_type' => 'declarative_memory',
                                'type' => $decoded['type'] ?? '',
                                'content' => $decoded['content'] ?? '',
                                'existingId' => $decoded['existingId'] ?? null,
                                'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                            ];

                            $confirmationPayload = [
                                'confirmation_type' => 'declarative_memory',
                                'type' => $decoded['type'] ?? '',
                                'content' => $decoded['content'] ?? '',
                                'existingId' => $decoded['existingId'] ?? null,
                                'expires_at' => $pendingConfirmation['expires_at'],
                            ];
                        } else {
                            // Default: execute_operation (api_call), or its
                            // scope_surface variant — same base shape, plus
                            // the three extra scope fields when present.
                            // $confirmationType is read back from $decoded
                            // above rather than hard-coded, so a third
                            // confirmation_type value survives the pause
                            // unchanged.
                            $pendingConfirmation = [
                                'tool_name' => 'execute_operation',
                                'confirmation_type' => $confirmationType,
                                'operationId' => $decoded['operationId'],
                                'method' => $decoded['method'],
                                'path' => $decoded['path'],
                                'arguments' => $decoded['parameters'] ?? [],
                                'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                            ];

                            $confirmationPayload = [
                                'confirmation_type' => $confirmationType,
                                'operationId' => $decoded['operationId'],
                                'method' => $decoded['method'],
                                'path' => $decoded['path'],
                                'arguments' => $decoded['parameters'] ?? [],
                                'expires_at' => $pendingConfirmation['expires_at'],
                            ];

                            if ($confirmationType === 'scope_surface') {
                                $pendingConfirmation['files_touched_so_far'] = $decoded['files_touched_so_far'] ?? [];
                                $pendingConfirmation['would_add'] = $decoded['would_add'] ?? null;
                                $pendingConfirmation['threshold'] = $decoded['threshold'] ?? null;

                                $confirmationPayload['files_touched_so_far'] = $pendingConfirmation['files_touched_so_far'];
                                $confirmationPayload['would_add'] = $pendingConfirmation['would_add'];
                                $confirmationPayload['threshold'] = $pendingConfirmation['threshold'];
                            } elseif ($confirmationType === 'git_commit') {
                                // 126-git-operations-confirmation, US2:
                                // the same "extra fields alongside the
                                // common envelope" widening scope_surface
                                // established immediately above, now for
                                // git_commit's own files/diff_stat
                                // (data-model.md §2). Without this branch
                                // gitOperationConfirmationPreview()'s
                                // extra fields are silently dropped here,
                                // never reaching the paused message or the
                                // confirmation payload handed back to the
                                // caller.
                                $pendingConfirmation['files'] = $decoded['files'] ?? [];
                                $pendingConfirmation['diff_stat'] = $decoded['diff_stat'] ?? null;

                                $confirmationPayload['files'] = $pendingConfirmation['files'];
                                $confirmationPayload['diff_stat'] = $pendingConfirmation['diff_stat'];
                            } elseif ($confirmationType === 'git_publish') {
                                // 126-git-operations-confirmation, US3: the
                                // same "extra fields alongside the common
                                // envelope" widening, now for git_publish's
                                // own remote/branch/pinned_head/
                                // remote_url_sanitized/commits_ahead/
                                // creates_remote_branch (data-model.md §2).
                                $pendingConfirmation['remote'] = $decoded['remote'] ?? null;
                                $pendingConfirmation['branch'] = $decoded['branch'] ?? null;
                                $pendingConfirmation['pinned_head'] = $decoded['pinned_head'] ?? null;
                                $pendingConfirmation['remote_url_sanitized'] = $decoded['remote_url_sanitized'] ?? null;
                                $pendingConfirmation['commits_ahead'] = $decoded['commits_ahead'] ?? [];
                                $pendingConfirmation['creates_remote_branch'] = $decoded['creates_remote_branch'] ?? null;

                                $confirmationPayload['remote'] = $pendingConfirmation['remote'];
                                $confirmationPayload['branch'] = $pendingConfirmation['branch'];
                                $confirmationPayload['pinned_head'] = $pendingConfirmation['pinned_head'];
                                $confirmationPayload['remote_url_sanitized'] = $pendingConfirmation['remote_url_sanitized'];
                                $confirmationPayload['commits_ahead'] = $pendingConfirmation['commits_ahead'];
                                $confirmationPayload['creates_remote_branch'] = $pendingConfirmation['creates_remote_branch'];
                            } elseif ($confirmationType === 'git_branch') {
                                // 126-git-operations-confirmation, US4: the
                                // same "extra fields alongside the common
                                // envelope" widening, now for git_branch's
                                // own branch_name/start_point_resolved
                                // (data-model.md §2).
                                $pendingConfirmation['branch_name'] = $decoded['branch_name'] ?? null;
                                $pendingConfirmation['start_point_resolved'] = $decoded['start_point_resolved'] ?? null;

                                $confirmationPayload['branch_name'] = $pendingConfirmation['branch_name'];
                                $confirmationPayload['start_point_resolved'] = $pendingConfirmation['start_point_resolved'];
                            } elseif ($confirmationType === 'git_rewrite_history') {
                                // 126-git-operations-confirmation, US5: the
                                // same "extra fields alongside the common
                                // envelope" widening, now for
                                // git_rewrite_history's own
                                // commits_removed_from_branch/
                                // uncommitted_changes_would_be_discarded/
                                // discarded_paths (data-model.md §2).
                                $pendingConfirmation['commits_removed_from_branch'] = $decoded['commits_removed_from_branch'] ?? [];
                                $pendingConfirmation['uncommitted_changes_would_be_discarded'] = $decoded['uncommitted_changes_would_be_discarded'] ?? null;
                                $pendingConfirmation['discarded_paths'] = $decoded['discarded_paths'] ?? [];

                                $confirmationPayload['commits_removed_from_branch'] = $pendingConfirmation['commits_removed_from_branch'];
                                $confirmationPayload['uncommitted_changes_would_be_discarded'] = $pendingConfirmation['uncommitted_changes_would_be_discarded'];
                                $confirmationPayload['discarded_paths'] = $pendingConfirmation['discarded_paths'];
                            }
                        }

                        // Close the tool action as awaiting confirmation and store
                        // action_id in tool_data for the resuming process (T029b).
                        //
                        // $activeActionId is deliberately NOT nulled out
                        // here (unlike this method's other closeAction()
                        // call sites) -- this branch returns immediately
                        // below, so nulling it served no
                        // double-close-prevention purpose and only
                        // corrupted the action_id the pause message is
                        // about to be stored with, a few lines down. That
                        // silently broke resume()/resumeSync()'s "resolve
                        // the inbound paused action" step for every run's
                        // *first* confirmed write/delete (its action row
                        // was left permanently awaiting_confirmation,
                        // uncounted by
                        // RunTraceQuery::changedFilesFromRunTrace()/
                        // scopeSurfaceStateForRun()) -- found while testing
                        // scope-surfacing's running file count, which
                        // depends on every confirmed write actually being
                        // recorded, starting with the first one.
                        if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                            $this->runTraceRecorder->closeAction(
                                $activeActionId,
                                ActionOutcome::AwaitingConfirmation,
                            );
                        }

                        // Store message with pending confirmation. The step stays
                        // open across the pause; step_id and paused_at let the
                        // resuming process close it with its human-wait portion.
                        // Results of calls that already
                        // ran earlier in this batch are kept, and the calls after
                        // this one are answered as not executed.
                        $assistantMessage = $this->storePausedTurn(
                            $conversation,
                            $content ?: '',
                            $toolCalls,
                            PauseKind::Confirmation,
                            $pendingConfirmation,
                            new PausedTurnContext(
                                pausedToolCallId: $toolCallId,
                                pendingToolResults: array_merge($toolResults, $this->laterBatchDelegationResults($toolCalls, $tcIndex, $batchDelegationResults)),
                                iteration: $iteration,
                                runId: $runId,
                                stepId: $currentStepId,
                                actionId: $activeActionId,
                            ),
                        );

                        return [
                            'status' => 'confirmation_required',
                            'content' => $content ?: '',
                            'message_id' => $assistantMessage->id,
                            'confirmation' => $confirmationPayload,
                        ];
                    }

                    // Close tool action on normal completion. Feature 111 (US1):
                    // record the page/text envelope (JSON) as the action content
                    // so the consulted-source manifest (T014) can read source.url.
                    //
                    // A tool call that executed without throwing can still have
                    // failed at the target's own level (a permitted operation
                    // called with a bad argument, for example) -- $decoded is
                    // already computed above, and a top-level "error" key in it
                    // is exactly what allExecuteOperationsSucceeded() a little
                    // further down this same method already treats as a failed
                    // tool result for its own auto-stop decision. Checking it
                    // here too means the action record itself never reports
                    // that failure as a success -- the two checks read the same
                    // signal for two different purposes rather than disagreeing
                    // about what "failed" means.
                    if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                        $actionContent = ($toolName === 'execute_operation' && ($arguments['operationId'] ?? '') === self::PAGE_TEXT_OPERATION_ID)
                            ? $result
                            : null;
                        $refusedAsk = $toolName === 'ask_user' ? QuestionRefusal::fromToolResult($decoded) : null;
                        if ($refusedAsk !== null) {
                            $this->runTraceRecorder->closeAction(
                                $activeActionId,
                                ActionOutcome::Failure,
                                $refusedAsk->actionFailureReason(),
                                $refusedAsk->snapshot($arguments, now()),
                            );
                        } elseif (is_array($decoded) && is_string($decoded['error'] ?? null)) {
                            $this->runTraceRecorder->closeAction(
                                $activeActionId,
                                ActionOutcome::Failure,
                                Str::limit($decoded['error'], 500),
                                $actionContent,
                            );
                        } else {
                            $this->runTraceRecorder->closeAction($activeActionId, ActionOutcome::Success, null, $actionContent);
                        }
                        $activeActionId = null;
                    }

                    // A scheduler-triggered retry sequence (above) that
                    // never produced a usable result -- either the first
                    // attempt was never transient, or every retry up to
                    // retry_limit failed too -- has already had its last
                    // attempt's action closed Failure by the block just
                    // above (the same $decoded['error'] check every
                    // ordinary failed tool call goes through). It does not
                    // stop the run here: the model still gets this result
                    // fed back like any other failed tool call, so it can
                    // produce its own report (FR-012) -- $unrecoverableFailureReason,
                    // set at the dispatch site above, is what makes this
                    // run's own eventual close use RunEndState::Failed
                    // instead of Completed once the model's own turn ends
                    // the loop, regardless of how its report words the
                    // outcome.

                    // C4: the call is completed with its result (a pause
                    // marker returns early above, so this is reached only
                    // for an executed call). The batch path already
                    // recorded its members in resolveDelegateToHelperBatchResults.
                    // A failed (exhausted) call still completed -- it ran to
                    // a conclusion -- so it is marked completed with its
                    // error result rather than left started (a started-but-
                    // uncompleted call would be re-run on a resume, the
                    // silent re-execution this ledger exists to prevent).
                    // A non-JSON error result is normalised to an object.
                    if ($checkpointStepRef !== null) {
                        app(CheckpointedToolExecutor::class)->recordCompleted(
                            $checkpointStepRef,
                            $toolCallId,
                            is_array($decoded) ? $decoded : ['error' => (string) $result],
                        );
                    }

                    // Tool executed (not a confirmation pause) — record its outcome.
                    $this->recordToolMetric($conversation, $attemptGroupId, $toolName, $decoded);

                    // Site 4: ContextReshape around condenseToolResult in run().
                    $activeActionId = null;
                    $toolResultEntry = $this->condenseToolResult($result, $conversation->id, $toolName);
                    $condenseMethod = $toolResultEntry['method'] ?? null;
                    if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                        $activeActionId = $this->runTraceRecorder->openAction(
                            $currentStepId,
                            ActionType::ContextReshape,
                            $condenseMethod ?? 'passthrough',
                            null,
                        );
                    }
                    if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                        $this->runTraceRecorder->closeAction($activeActionId, ActionOutcome::Success);
                        $activeActionId = null;
                    }

                    $toolResults[] = [
                        'tool_call_id' => $toolCallId,
                        'content' => $toolResultEntry['content'],
                    ] + array_filter($toolResultEntry, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed']), ARRAY_FILTER_USE_KEY);
                }

                // Store the assistant message with tool data and continue loop
                app(FaultInjector::class)->reach('before_step_message');
                $stepMessageAttributes = [
                    'conversation_id' => $conversation->id,
                    'content' => $content ?: '',
                    'role' => 'assistant',
                    'user' => $conversation->character,
                    'responseTime' => 0,
                    'tool_data' => [
                        'tool_calls' => $toolCalls,
                        'tool_results' => $toolResults,
                        'iteration' => $iteration,
                        'pending_confirmation' => null,
                    ],
                ];
                // A resumed step's message takes its place in the
                // conversation at the moment the model's response was
                // recorded, not when the resume wrote it: a message the user
                // posted during the interruption stays after the turn it
                // followed, so it is still picked up as unprocessed.
                if ($isResumedIteration && !empty($recorded['recorded_at'])) {
                    $stepMessageAttributes['created_at'] = Carbon::parse($recorded['recorded_at']);
                }
                $assistantMessage = Message::create($stepMessageAttributes);
                app(FaultInjector::class)->reach('after_step_message');

                // Fire AgentTurnCompleted for scratch memory cleanup (T013)
                \Illuminate\Support\Facades\Event::dispatch(
                    new AgentTurnCompleted((string)$iteration, $conversation->id)
                );

                // Close the current step before continuing to the next iteration.
                // A new step will be opened at the top of the next loop iteration.
                if ($this->runTraceRecorder !== null && $runId !== null && $currentStepId !== null) {
                    // C5: the step is committed — naming the assistant message
                    // that holds its tool_results — before it closes.
                    $this->checkpoint(fn () => app(RunCheckpoint::class)->commitStep($runId, $currentStepId, $assistantMessage->id));
                    $this->runTraceRecorder->closeStep(
                        $currentStepId,
                        RunEndState::Completed,
                    );
                    $currentStepId = null;
                }

                // The recorded response is consumed by this iteration: clear
                // the resume flags so the following iterations make fresh
                // model calls (the dispositions and the recorded response
                // apply to this one tool batch only).
                $recorded = null;
                $resumedDispositions = null;
                $isResumedIteration = false;

                // If all tool calls were successful execute_operation calls
                // that changed something, stop the loop — no need for a
                // summary response from the LLM. A read goes on to the next
                // iteration (see allExecuteOperationsSucceeded()).
                // An unattended run is excluded from this shortcut: nobody is
                // watching it happen live, so the only place a fully-successful
                // run's outcome can ever be stated is a report the model itself
                // produces, exactly like the failed and partial cases already
                // require one more turn to state their outcome. Skipping this
                // turn here would leave a fully-successful triggered run with
                // no report at all -- not merely a report indistinguishable
                // from success, but no report whatsoever.
                //
                // A run whose final answer has to satisfy a result schema (a
                // delegated helper's) is excluded for the same reason: the
                // answer is the result, and stopping here would hand its
                // delegator an empty one.
                if (!$unattended && !$shouldValidate && $this->allExecuteOperationsSucceeded($toolCalls, $toolResults, $conversation->id)) {
                    $agentId = $conversation->character ?? $conversation->id;
                    $conversation->update(['is_processing' => false]);

                    // Close any open step and the run as completed.
                    if ($this->runTraceRecorder !== null && $runId !== null) {
                        if ($currentStepId !== null) {
                            $this->runTraceRecorder->closeStep(
                                $currentStepId,
                                RunEndState::Completed,
                            );
                        }
                        $this->runTraceRecorder->closeRun(
                            $runId,
                            RunEndState::Completed,
                        );
                    }

                    return [
                        'status' => 'completed',
                        'content' => '',
                        'message_id' => null,
                    ];
                }
            }

            // Max iterations exceeded
            $agentId = $conversation->character ?? $conversation->id;
            $conversation->update(['is_processing' => false]);

            // Close the run as stopped_early.
            if ($this->runTraceRecorder !== null && $runId !== null) {
                if ($currentStepId !== null) {
                    $this->runTraceRecorder->closeStep(
                        $currentStepId,
                        RunEndState::StoppedEarly,
                        'Maximum iterations reached',
                    );
                }
                $this->runTraceRecorder->closeRun(
                    $runId,
                    RunEndState::StoppedEarly,
                    'Maximum iterations reached',
                );
            }

            return [
                'status' => 'error',
                'content' => 'Maximum iterations reached',
                'message_id' => null,
                'code' => 'max_iterations',
            ];
        } catch (UnattendedActionRefusedException $e) {
            // The unattended refuse-and-stop guarantee: never re-thrown,
            // never left pending for a human who is not present to answer
            // it. Closed in the same action-before-step-before-run order
            // the generic \Throwable branch below uses, then StoppedEarly
            // rather than Failed -- this is an expected, designed-for
            // outcome, not a crash.
            $conversation->update(['is_processing' => false]);

            if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                $this->runTraceRecorder->closeAction(
                    $activeActionId,
                    ActionOutcome::Failure,
                    Str::limit($e->getMessage(), 500),
                );
            }

            if ($this->runTraceRecorder !== null && $runId !== null) {
                if ($currentStepId !== null) {
                    $this->runTraceRecorder->closeStep(
                        $currentStepId,
                        RunEndState::StoppedEarly,
                        Str::limit($e->getMessage(), 500),
                    );
                }
                $this->runTraceRecorder->closeRun(
                    $runId,
                    RunEndState::StoppedEarly,
                    Str::limit($e->getMessage(), 500),
                );
            }

            // Isolated in its own inner try/catch, entirely separate from
            // the run-closing writes above: RunTraceRecorder::closeRun()'s
            // own enqueueForwarding()/broadcast() calls are isolated this
            // same way for exactly this reason -- a broadcast failure here
            // must never propagate and turn an already-closed run's return
            // value into an uncaught exception. No step existed yet when
            // the top-level guard fires before the loop's first iteration,
            // so a fresh one is opened to carry this notification action
            // and closed again immediately after; every other refusal
            // route reuses the step it already closed above, since
            // opening an action only needs a valid step id to resolve the
            // run it belongs to, not an open one.
            if ($this->runTraceRecorder !== null && $runId !== null && $conversation->user_id !== null) {
                $notifyStepId = $currentStepId ?? $this->runTraceRecorder->openStep($runId);
                $notifyActionId = $this->runTraceRecorder->openAction(
                    $notifyStepId,
                    ActionType::Notification,
                    'scheduler_trigger_run_refused',
                );

                try {
                    event(new SchedulerTriggerRunRefused(
                        (string) $conversation->user_id,
                        $runId,
                        $e->operationId,
                        $e->getMessage(),
                    ));

                    $this->runTraceRecorder->closeAction($notifyActionId, ActionOutcome::Success);
                } catch (\Throwable $notifyError) {
                    $this->runTraceRecorder->closeAction(
                        $notifyActionId,
                        ActionOutcome::Failure,
                        Str::limit($notifyError->getMessage(), 500),
                    );

                    Log::warning('AgentLoopService: failed to notify unattended run refusal', [
                        'run_id' => $runId,
                        'operation_id' => $e->operationId,
                        'error' => $notifyError->getMessage(),
                    ]);
                } finally {
                    if ($currentStepId === null) {
                        $this->runTraceRecorder->closeStep($notifyStepId, RunEndState::Completed);
                    }
                }
            }

            return [
                'status' => 'stopped_unauthorized',
                'operation_id' => $e->operationId,
                'reason' => $e->getMessage(),
            ];
        } catch (LeaseLost $e) {
            // The lease was lost mid-run: another process took the run over
            // (or the run was cancelled and the lease released). This
            // process is superseded — it closes nothing, because the new
            // holder is now responsible for the run, and reports the
            // supersession.
            return ['status' => 'superseded'];
        } catch (\Throwable $e) {
            $agentId = $conversation->character ?? $conversation->id;
            $conversation->update(['is_processing' => false]);

            // Close any open action with Failure outcome before closing the step.
            if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                $this->runTraceRecorder->closeAction(
                    $activeActionId,
                    ActionOutcome::Failure,
                    Str::limit($e->getMessage(), 500),
                );
            }

            // Close the run as failed. The recorder catches errors, so this is safe before rethrow.
            if ($this->runTraceRecorder !== null && $runId !== null) {
                if ($currentStepId !== null) {
                    $this->runTraceRecorder->closeStep(
                        $currentStepId,
                        RunEndState::Failed,
                        Str::limit($e->getMessage(), 500),
                    );
                }
                $this->runTraceRecorder->closeRun(
                    $runId,
                    RunEndState::Failed,
                    Str::limit($e->getMessage(), 500),
                );
            }


            throw $e;
        }
    }

    /**
     * Synchronous confirmation resolution for external channel integrations.
     */
    public function resumeSync(Conversation $conversation, Message $message, bool $approved, bool $decisionRecorded = false): array
    {
        $toolData = $message->tool_data;
        $pending = $toolData['pending_confirmation'] ?? null;
        $runId = $toolData['run_id'] ?? null;

        // See resume() — the synchronous sibling is gated identically, and for
        // the same reason: a human wait of up to confirmation_timeout is a
        // window in which the ceiling can be crossed by somebody else.
        // The shared prologue also re-checks shared-agent revocation and
        // re-runs routing/specialist fallback; see resume().
        if (($revokedStop = $this->resumePrologue($conversation, $runId, $toolData['step_id'] ?? null)) !== null) {
            return $revokedStop;
        }

        if (!$pending) {
            throw new \RuntimeException('No pending confirmation found on this message.');
        }

        $expiresAt = Carbon::parse($pending['expires_at']);
        if (!$decisionRecorded && $expiresAt->isPast()) {
            $agentId = $conversation->character ?? $conversation->id;
            $conversation->update(['is_processing' => false]);


            throw new \RuntimeException('Confirmation has expired.');
        }

        // The continuation runs under a fresh claim: mint the next dispatch
        // id while the run is paused, then claim the lease. A lost claim
        // means another resumer already took the run; return as if the
        // confirmation were already consumed. With run tracing off there is
        // no run row to claim — the continuation simply runs. A decision
        // recorded before an interruption is carried out by the resume that
        // already holds the run.
        if (!$decisionRecorded && $runId !== null && $this->checkpointNow()) {
            $dispatch = app(RunLease::class)->mintDispatch($runId, ['paused']);
            // A continuation that rewinds a run not in a paused state
            // (a pre-lease run, or a reset end_state without a reset
            // resume_state) still needs the lease for its model calls;
            // fall back to minting for any live run. The claim below
            // still loses to a live lease held by another process.
            if ($dispatch === null) {
                $dispatch = app(RunLease::class)->mintDispatchForLiveRun($runId);
            }
            if ($dispatch !== null) {
                $claim = app(RunLease::class)->claim($runId, $dispatch);
                if (!$claim->won) {
                    if ($claim->reason === 'cancelled' && app(RunResumer::class)->refuseIfCancelled($runId)) {
                        return ['status' => 'stopped', 'code' => 'cancelled', 'content' => '', 'message_id' => null];
                    }

                    return ['status' => 'superseded'];
                }

                $this->recordConfirmationDecision($message, $approved);
                app(FaultInjector::class)->reach('during_pause_resume');
            }
        }

        $toolCallId = PausedTurnWriter::pausedToolCallId($toolData);
        $pendingStepId = $toolData['step_id'] ?? null;

        // Read inbound paused action id (T029c). Null if the message was paused
        // before this feature shipped — safe no-op per C13.
        $inboundActionId = $toolData['action_id'] ?? null;

        // Shared attempt group ID for this resumed turn (confirmed call + any
        // follow-on LLM calls and tool invocations in the continuation loop).
        $attemptGroupId = (string) \Illuminate\Support\Str::uuid();

        // Recover run_id and step_id from tool_data.
        // If step_id is present, close it with wait_ms (T059) — the step spans
        // the confirmation pause. If run_id is null (pre-feature), mint a fresh run.
        $this->capBudgetSeedAtPausedStep($conversation, $pendingStepId, $runId);
        [$runId, $currentStepId] = $this->openResumedSyncStep($conversation, $message, $toolData, $runId, $attemptGroupId);

        // 112-coding-agent (US1, data-model.md §6): tracks whether
        // executeApiCall() genuinely ran, so a chain-check rejection below
        // (approved by the user, but blocked by a since-narrowed ancestor
        // permission) is never recorded as an executed change either —
        // only a real execution ever produces change-report content.
        $apiCallExecuted = false;

        // Read back exactly like resume()'s identical variable,
        // immediately above the same relative point in that sibling
        // method — resumeSync() has no declarative_memory branch of its
        // own, but does need to recognize a scope_surface pause so
        // approving it never executes the underlying operation.
        $confirmationType = $pending['confirmation_type'] ?? 'api_call';

        // The approved call runs in its own step (distinct from the resumed
        // step the continuation uses): open it (C1), record the model
        // response (C2) so the call starts not_started, and open its tool
        // action. A kill between C2 and the start marker leaves the call
        // not_started, so a resume neither repeats it blindly nor assumes
        // it did not happen.
        $approvedCall = null;
        $stepRef = null;
        $approvedActionId = null;
        if ($approved) {
            foreach ($toolData['tool_calls'] ?? [] as $call) {
                if (($call['id'] ?? null) === $toolCallId) {
                    $approvedCall = $call;

                    break;
                }
            }
        }
        if ($approved && $approvedCall !== null && $runId !== null && $this->runTraceRecorder !== null) {
            $resumedIteration = ($toolData['iteration'] ?? 1) + 1;
            $approvedStepId = $this->runTraceRecorder->openStep($runId, null, (string) Str::uuid());
            if ($approvedStepId !== null) {
                $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $approvedStepId, $resumedIteration));
                $this->checkpoint(fn () => app(RunCheckpoint::class)->recordModelResponse($approvedStepId, '', [$approvedCall]));
                $stepRef = new StepRef($runId, $approvedStepId, $resumedIteration);
                $approvedActionId = $this->runTraceRecorder->openAction(
                    $approvedStepId,
                    ActionType::ToolInvocation,
                    $pending['tool_name'] ?? 'execute_operation',
                    null,
                    null,
                    $toolCallId,
                );
            }
        }

        // The approved call's execution, extracted so the funnel can
        // bracket it (C3 before, C4 after). It sets $resultContent and
        // $pausedResult (and $apiCallExecuted) as side effects.
        $executeApproved = function () use (&$resultContent, &$pausedResult, &$apiCallExecuted, $pending, $confirmationType, $conversation, $attemptGroupId, $inboundActionId, $toolCallId) {
            if ($confirmationType === 'scope_surface') {
                // See resume()'s identical branch for the full rationale:
                // approving the aggregate scope acknowledgment never itself
                // writes or deletes the file that triggered it — it only lets
                // the loop continue so the model reissues that file's own
                // operation, which this time reaches its ordinary per-file
                // confirmation.
                $resultContent = json_encode([
                    'scope_confirmed' => true,
                    'files_touched_so_far' => $pending['files_touched_so_far'] ?? [],
                    'would_add' => $pending['would_add'] ?? null,
                    'message' => 'Scope confirmed. Reissue the file operation to proceed with its own confirmation.',
                ]);

                $pausedResult = ['tool_call_id' => $toolCallId, 'content' => $resultContent];
            } elseif ($confirmationType === 'external_tool') {
                // See resume()'s identical branch for the full rationale:
                // re-resolved from the local cache by operationId rather than
                // trusted from whatever the pause itself carried.
                $externalTool = \ClarionApp\LlmClient\Models\McpClientTool::findBySyntheticId($pending['operationId'] ?? '');
                $externalServer = $externalTool?->server;

                if ($externalTool === null || $externalServer === null) {
                    $resultContent = json_encode([
                        'error' => 'This tool is no longer offered by its server. Search again for a current capability.',
                    ]);
                } else {
                    $resultContent = json_encode(app(McpClientToolExecutor::class)->execute($externalServer, $externalTool, $pending['arguments'] ?? []));
                    $apiCallExecuted = true;
                }

                $this->recordToolMetric(
                    $conversation,
                    $attemptGroupId,
                    $pending['tool_name'] ?? 'execute_operation',
                    json_decode($resultContent, true),
                );

                $pausedResult = ['tool_call_id' => $toolCallId, 'content' => $resultContent];
            } else {
                try {
                    // See resume()'s identical re-check, immediately above the
                    // same relative point in that sibling method
                    // (100-subagent-tool-restrictions, FR-004/FR-005/FR-006):
                    // resumeSync() also never routes through
                    // handleExecuteOperation() when resuming, so the ancestor-
                    // chain bound must be re-verified here rather than trusted
                    // from when the confirmation was first requested.
                    $chain = $this->effectiveBoundResolver->check($conversation, $pending['operationId']);

                    if (!$chain['allowed']) {
                        $resultContent = json_encode([
                            'error' => "Operation not permitted: ancestor agent \"{$chain['blocking_agent_name']}\" ({$chain['levels_up']} level(s) up in this delegation chain) does not permit \"{$pending['operationId']}\".",
                        ]);
                    } else {
                        $resultContent = $this->executeApiCall(
                            $pending['operationId'],
                            $pending['method'],
                            $pending['path'],
                            $pending['arguments'] ?? [],
                            $conversation
                        );
                        $apiCallExecuted = true;
                    }

                    // Record the confirmed operation's outcome (fire-and-forget).
                    $this->recordToolMetric(
                        $conversation,
                        $attemptGroupId,
                        $pending['tool_name'] ?? 'execute_operation',
                        json_decode($resultContent, true),
                    );

                    $pausedResult = ['tool_call_id' => $toolCallId, 'content' => $resultContent];
                } catch (\Throwable $e) {
                    // Close inbound action with Failure on execution error.
                    if ($this->runTraceRecorder !== null && $inboundActionId !== null) {
                        $this->runTraceRecorder->closeAction(
                            $inboundActionId,
                            ActionOutcome::Failure,
                            Str::limit($e->getMessage(), 500),
                        );
                    }
                    throw $e;
                }
            }

            return $resultContent;
        };

        if ($approved) {
            if ($stepRef !== null) {
                app(CheckpointedToolExecutor::class)->execute($stepRef, $approvedCall, $executeApproved, $approvedActionId, $conversation);
                app(CheckpointedToolExecutor::class)->recordCompleted($stepRef, $toolCallId, json_decode($resultContent, true));
                // C5: the approved call's step is committed, naming the paused
                // message that holds its result (the continuation uses the
                // resumed step opened by openResumedSyncStep), then closed —
                // the approved step is a standalone step holding the approved
                // call, distinct from the resumed step the continuation runs
                // in; leaving it open after the commit would leave a second
                // in_progress step beside the one the pause sits on.
                $this->checkpoint(fn () => app(RunCheckpoint::class)->commitStep($runId, $stepRef->stepId, (string) $message->id));
                $this->runTraceRecorder->closeStep($stepRef->stepId, RunEndState::Completed);
                if ($this->runTraceRecorder !== null && $approvedActionId !== null) {
                    $this->runTraceRecorder->closeAction($approvedActionId, ActionOutcome::Success);
                }
            } else {
                $executeApproved();
            }
        } else {
            $pausedResult = ['tool_call_id' => $toolCallId, 'content' => 'User cancelled this operation.'];

            $this->recordDeclinedCommandExecution($pending, $conversation);
        }

        // Resolve inbound paused action (T029c). Already-instrumented tool
        // invocation was paused at AwaitingConfirmation; now close it with the
        // outcome. If $inboundActionId is null (pre-feature message), this is
        // a safe no-op per contract C13.
        if ($this->runTraceRecorder !== null && $inboundActionId !== null) {
            if ($approved) {
                // A null content for any operationId other than the two
                // coding-workspace mutations, identical to today's
                // behavior. For those two, a scope_surface approval is
                // closed with its own distinct content shape (never the
                // ordinary change shape, since no write/delete actually
                // ran) so RunTraceQuery::scopeSurfaceStateForRun() can
                // tell the two apart — see resume()'s identical branch.
                $content = $confirmationType === 'scope_surface'
                    ? json_encode(['confirmation_type' => 'scope_surface', 'approved' => true])
                    : ($apiCallExecuted ? $this->codingWorkspaceChangeActionContent($pending['operationId'] ?? '', $pending['arguments'] ?? []) : null);

                $this->runTraceRecorder->closeAction(
                    $inboundActionId,
                    ActionOutcome::Success,
                    null,
                    $content,
                );
            } else {
                $this->runTraceRecorder->closeAction(
                    $inboundActionId,
                    ActionOutcome::Failure,
                    'User declined',
                );
            }
        }

        app(PausedTurnWriter::class)->consume($message, (string) $pausedResult['content']);

        return $this->continueSyncAfterPause(
            $conversation,
            $runId,
            $currentStepId,
            $attemptGroupId,
            ($toolData['iteration'] ?? 1) + 1,
        );
    }

    /**
     * Close the step that spanned a synchronous pause, recording the human
     * wait portion, and open the step the resumed work runs in. A paused
     * message from before run tracing has no run, so one is minted for the
     * resumed portion.
     *
     * @return array{0: ?string, 1: ?string}  the run id and the new step id
     */
    private function openResumedSyncStep(Conversation $conversation, Message $message, array $toolData, ?string $runId, string $attemptGroupId): array
    {
        if ($this->runTraceRecorder === null) {
            return [$runId, null];
        }

        $pendingStepId = $toolData['step_id'] ?? null;
        $resumedIteration = ($toolData['iteration'] ?? 1) + 1;

        if ($runId !== null) {
            if ($pendingStepId !== null) {
                $this->runTraceRecorder->closeStep(
                    $pendingStepId,
                    RunEndState::Completed,
                    null,
                    $this->confirmationWaitMs($toolData, $message),
                );
            }

            $newStepId = $this->runTraceRecorder->openStep($runId, null, $attemptGroupId);
            if ($newStepId !== null) {
                // C1: the resumed step is checkpointed open, carrying the
                // resumed iteration.
                $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $newStepId, $resumedIteration));
            }

            return [$runId, $newStepId];
        }

        $runId = $this->runTraceRecorder->openRun(
            \ClarionApp\LlmClient\ValueObjects\RunKind::Interactive,
            (string) $conversation->user_id,
            $conversation->id,
            streamed: false,
            model: $conversation->model,
            agentId: $conversation->character ?? $conversation->id,
        );

        // C0: the minted run is a fresh sync root run, checkpointed as it
        // opens. When run tracing is off, openRun() returns null and there
        // is no run to checkpoint.
        if ($runId !== null) {
            $this->checkpoint(fn () => app(RunCheckpoint::class)->openRun($runId, ResumeMode::Sync, ResumeDriver::Root, []));
        }

        $newStepId = $runId !== null ? $this->runTraceRecorder->openStep($runId, null, $attemptGroupId) : null;
        if ($newStepId !== null) {
            $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $newStepId, $resumedIteration));
        }

        return [$runId, $newStepId];
    }

    /**
     * Continue a synchronous run whose question was resolved, returning the
     * continuation's result exactly as run() would (including another
     * `awaiting_user` when the agent asks again).
     *
     * QuestionResumer has already answered the paused `ask_user` call with
     * $resolution's outcome, so this runs the shared resume prologue, closes
     * the step that spanned the wait, and continues the synchronous loop.
     */
    public function resumeQuestionSync(Conversation $conversation, Message $message, QuestionResolution $resolution): array
    {
        if (!$resolution->state->continuesRun()) {
            throw new \LogicException("A question resolved as {$resolution->state->value} does not continue its run.");
        }

        $toolData = is_array($message->tool_data) ? $message->tool_data : [];
        $runId = $toolData['run_id'] ?? null;

        if (($revokedStop = $this->resumePrologue($conversation, $runId, $toolData['step_id'] ?? null)) !== null) {
            return $revokedStop;
        }

        $attemptGroupId = (string) \Illuminate\Support\Str::uuid();
        [$runId, $currentStepId] = $this->openResumedSyncStep($conversation, $message, $toolData, $runId, $attemptGroupId);

        return $this->continueSyncAfterPause(
            $conversation,
            $runId,
            $currentStepId,
            $attemptGroupId,
            ($toolData['iteration'] ?? 1) + 1,
        );
    }

    /**
     * Pause a synchronous turn on a valid `ask_user` call: store the turn as
     * its paused assistant message and open the question, which records the
     * pause, shows the question (with the turn's assistant text above it,
     * since a synchronous caller receives no reply content) and delivers it
     * through the conversation's channel before this returns.
     *
     * Returns the `awaiting_user` result when the run is suspended, or the
     * tool result to give the call instead when the question was refused.
     *
     * @param  array<string, mixed>  $marker  the normalized question
     * @param  list<array<string, mixed>>  $pendingToolResults  results of the
     *   calls already executed in this batch
     * @return array<string, mixed>|string
     */
    private function pauseSyncForQuestion(
        Conversation $conversation,
        string $content,
        array $toolCalls,
        array $marker,
        string $toolCallId,
        ?string $actionId,
        array $pendingToolResults,
        int $iteration,
        ?string $runId,
        ?string $stepId,
    ): array|string {
        $paused = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $content,
            'role' => 'assistant',
            'user' => $conversation->character,
            'responseTime' => 0,
            'tool_data' => ['tool_calls' => $toolCalls],
        ]);

        try {
            $opened = app(AgentQuestionService::class)->open(new OpenQuestionRequest(
                conversation: $conversation,
                request: AskUserRequest::fromMarker($marker),
                runId: $runId,
                stepId: $stepId,
                actionId: $actionId,
                pausedMessage: $paused,
                toolCallId: $toolCallId,
                resumeMode: OpenQuestionRequest::RESUME_SYNC,
                preamble: $content,
                pendingToolResults: $pendingToolResults,
                iteration: $iteration,
            ));
        } catch (\Throwable $e) {
            // Once the question is committed the paused turn belongs to it:
            // the failure came from resuming an undeliverable question
            // inline, which has already closed the run, so it propagates
            // like any other failure of the synchronous loop.
            if (AgentQuestion::where('paused_message_id', $paused->id)->exists()) {
                throw $e;
            }

            $paused->delete();
            Log::error('AgentLoopService: could not open the question', [
                'conversation_id' => $conversation->id,
                'tool_call_id' => $toolCallId,
                'error' => $e->getMessage(),
            ]);

            return json_encode(['error' => 'The question could not be asked: '.$e->getMessage()]);
        }

        if ($opened instanceof QuestionRefusal) {
            // The turn is stored once, with every result, when the batch
            // completes; this paused copy was never used.
            $paused->delete();

            return $opened->toToolResult();
        }

        if ($opened->resumeResult !== null) {
            return $opened->resumeResult;
        }

        return [
            'status' => 'awaiting_user',
            'conversation_id' => $conversation->id,
            'message_id' => $opened->displayMessage->id,
            'question_id' => $opened->question->id,
            'content' => '',
        ];
    }

    /**
     * Continue the synchronous agent loop after a paused turn was answered,
     * from $iteration, on the step already opened for the resumed work.
     */
    private function continueSyncAfterPause(
        Conversation $conversation,
        ?string $runId,
        ?string $currentStepId,
        string $attemptGroupId,
        int $iteration,
    ): array {
        $previousTaskBudgetId = Context::get('task_budget_id');
        $this->enterTaskBudgetContext($conversation);

        try {
            return $this->continueSyncLoop($conversation, $runId, $currentStepId, $attemptGroupId, $iteration);
        } finally {
            $this->restoreTaskBudgetContext($previousTaskBudgetId);
        }
    }

    private function continueSyncLoop(
        Conversation $conversation,
        ?string $runId,
        ?string $currentStepId,
        string $attemptGroupId,
        int $iteration,
    ): array {
        // Resolved once, before buildToolsPayload()/applyContextWindowTrim()
        // are called — never re-evaluated inside this method's own loop, so
        // every iteration of this continuation uses one frozen decision.
        $decision = app(DegradationGate::class)->forRun($runId);

        $tools = $this->buildToolsPayload($decision->withheldTools, $conversation);
        $formattedTools = $this->formatTools($conversation, $tools);

        // Bounded by the task budget alone, checked before every model call.
        for (;; $iteration++) {
            // Cancellation: a cancelled run
            // closes stopped_early here, before the budget gate, with no
            // further model call or tool.
            if ($this->cancelCauseFor($runId) !== null) {
                $this->closeCancelledRun($conversation, $runId, $currentStepId);
                return ['status' => 'stopped', 'code' => 'cancelled', 'content' => '', 'message_id' => null];
            }

            $budgetDecision = app(TaskBudgetGate::class)->beforeStep($conversation, $runId);
            if ($budgetDecision->isStop()) {
                // The step opened for this iteration never started: the
                // stop closes it.
                return $this->stopAtTaskBudget($conversation, $budgetDecision, $runId, $currentStepId, $iteration, 'sync')
                    ?? ['status' => 'stopped', 'code' => 'task_budget_reached', 'content' => '', 'message_id' => null];
            }

            $rawMessages = $this->buildMessagesPayload($conversation, $runId);

            // Site 7: ContextReshape around applyContextWindowTrim in resumeSync().
            $reshapeActionId = null;
            if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                $reshapeActionId = $this->runTraceRecorder->openAction(
                    $currentStepId,
                    ActionType::ContextReshape,
                    'window_trim',
                    $attemptGroupId,
                );
            }
            $trimmed = $this->applyContextWindowTrim($conversation, $rawMessages, $attemptGroupId, $decision);
            if ($this->runTraceRecorder !== null && $reshapeActionId !== null) {
                $this->runTraceRecorder->closeAction($reshapeActionId, ActionOutcome::Success);
            }

            $formatted = $this->formatMessages($conversation, $trimmed);

            // Site 5: LlmRequest around callLlmSync in resumeSync().
            $llmActionId = null;
            $modelName = $conversation->model;
            if ($modelName === null) {
                $modelName = config('llm-client.providers.' . $conversation->effectiveProviderType->value . '.default_model');
            }
            if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                $llmActionId = $this->runTraceRecorder->openAction(
                    $currentStepId,
                    ActionType::LlmRequest,
                    $modelName,
                    $attemptGroupId,
                );
            }
            // Extend the run's lease over the model call that follows.
            $this->extendLeaseBeforeModelCall($runId);

            $attempt = $this->callLlmSyncWithProviderRetry(
                $conversation,
                $runId,
                $currentStepId,
                $llmActionId,
                null,
                fn () => $this->callLlmSync(
                    $conversation,
                    $formatted['messages'],
                    $formattedTools,
                    $formatted['system'],
                    modelOverride: $decision->effectiveModel,
                    serverIdOverride: $decision->effectiveServerId,
                ),
                fn () => $this->runTraceRecorder->openAction($currentStepId, ActionType::LlmRequest, $modelName, $attemptGroupId),
            );
            if ($attempt['stop'] !== null) {
                return $attempt['stop'];
            }
            $response = $attempt['response'];
            if ($this->runTraceRecorder !== null && $llmActionId !== null) {
                $this->runTraceRecorder->closeAction($llmActionId, ActionOutcome::Success);
            }

            // Record LLM usage metrics (fire-and-forget, never throws)
            $this->recordUsageMetric($conversation, $attemptGroupId, $response, $formatted['messages']);

            $choice = $response['choices'][0] ?? null;
            if (!$choice) {
                $agentId = $conversation->character ?? $conversation->id;
                $conversation->update(['is_processing' => false]);


                return ['status' => 'error', 'content' => 'No response from LLM', 'message_id' => null];
            }

            $responseMessage = $choice['message'] ?? [];
            $content = $responseMessage['content'] ?? '';
            $toolCalls = $responseMessage['tool_calls'] ?? [];

            // C2: the model response is recorded before any tool runs.
            if ($runId !== null && $currentStepId !== null) {
                $this->checkpoint(fn () => app(RunCheckpoint::class)->recordModelResponse($currentStepId, $content, $toolCalls));
            }
            app(FaultInjector::class)->reach('after_model_recorded');

            if (empty($toolCalls)) {
                // A response completing under a crossed reduction threshold
                // is disclosed, never silently returned as if it were
                // ordinary (085-graceful-degradation, FR-004, research.md
                // D10) — mirrors run()'s own completion-branch wiring
                // verbatim (T048), the disclosure sentence prepended to the
                // same $content both the stored message and the returned
                // array read below, so the two can never disagree about
                // what the user was told.
                $degradationBlock = null;
                if ($decision->outcome === DegradationDecision::OUTCOME_REDUCED) {
                    $disclosure = $decision->composeDisclosure();
                    if ($disclosure !== null) {
                        $content = $disclosure.' '.$content;
                    }
                    $degradationBlock = $decision->toDisclosureArray();
                }

                // A routing decision, if any is still undisclosed, is
                // announced here — after the degradation block and before
                // the handoff block, mirroring run()'s own insertion
                // verbatim (102-router-pattern, US2, contracts §6's
                // ordering).
                $routingDisclosure = $this->composeRoutingDisclosure($conversation);
                if ($routingDisclosure !== null) {
                    $content = $routingDisclosure.' '.$content;
                }

                // A handoff, if any is still undisclosed, is announced
                // here — after the degradation block so it prepends last,
                // landing first in the final string (093-agent-handoff,
                // US2, contracts §2's own ordering; mirrors run()'s own
                // wiring verbatim).
                $handoffDisclosure = $this->composeHandoffDisclosure($conversation);
                if ($handoffDisclosure !== null) {
                    $content = $handoffDisclosure.' '.$content;
                }

                app(FaultInjector::class)->reach('before_step_message');
                $assistantMessage = Message::create([
                    'conversation_id' => $conversation->id,
                    'content' => $content,
                    'role' => 'assistant',
                    'user' => $conversation->character,
                    'responseTime' => 0,
                    'tool_data' => $degradationBlock !== null ? ['degradation' => $degradationBlock] : null,
                ]);
                app(FaultInjector::class)->reach('after_step_message');

                // Close the step and run on completion. The step is
                // committed first — naming the assistant message that
                // holds its reply — so the run's terminal UPDATE, which
                // clears the lease, is the last word on it.
                if ($this->runTraceRecorder !== null && $runId !== null) {
                    if ($currentStepId !== null) {
                        $this->checkpoint(fn () => app(RunCheckpoint::class)->commitStep($runId, $currentStepId, $assistantMessage->id));
                        $this->runTraceRecorder->closeStep(
                            $currentStepId,
                            RunEndState::Completed,
                        );
                    }
                    $this->runTraceRecorder->closeRun(
                        $runId,
                        RunEndState::Completed,
                    );
                }

                $agentId = $conversation->character ?? $conversation->id;
                $conversation->update(['is_processing' => false]);


                return [
                    'status' => 'completed',
                    'content' => $content,
                    'message_id' => $assistantMessage->id,
                ] + ($degradationBlock !== null ? ['degraded' => true, 'degradation' => $degradationBlock] : []);
            }

            // Handle tool calls in the continuation
            $toolResults = [];

            // 101-parallel-subagent-execution (US1, Grounding note item 6
            // -- Site 6): the identical batch-detection check run()'s own
            // loop makes above, ahead of resumeSync()'s own,
            // structurally-equivalent loop.
            $batchDelegationResults = $this->resolveDelegateToHelperBatchResults($toolCalls, $conversation, $runId, $currentStepId, $iteration);

            foreach ($toolCalls as $tcIndex => $toolCall) {
                $toolName = $toolCall['function']['name'] ?? '';
                $arguments = json_decode($toolCall['function']['arguments'] ?? '{}', true) ?: [];
                $toolCallId = $toolCall['id'] ?? '';

                // See the identical check in run()'s own tool-call loop:
                // checked before every individual tool-call execution so a
                // burst within one LLM turn can be stopped mid-batch, with
                // every not-yet-executed call in the batch left coherently
                // answered.
                $workDecision = app(ConversationWorkGate::class)->evaluate($conversation->id);
                if ($workDecision->isStop()) {
                    foreach (array_slice($toolCalls, $tcIndex) as $unexecutedCall) {
                        $toolResults[] = [
                            'tool_call_id' => $unexecutedCall['id'] ?? '',
                            'content' => ConversationWorkDecision::UNEXECUTED_TOOL_RESULT,
                        ];
                    }

                    return $this->stopForConversationWorkCeiling(
                        $conversation,
                        $runId,
                        $currentStepId,
                        $toolCalls,
                        $toolResults,
                        $iteration,
                        $workDecision,
                    );
                }

                // See the identical check in run()'s own tool-call loop
                // (085-graceful-degradation, research.md D6): beside, never
                // inside, the ConversationWorkGate check above.
                if (in_array($toolName, $decision->withheldTools, true)) {
                    foreach (array_slice($toolCalls, $tcIndex) as $unexecutedCall) {
                        $toolResults[] = [
                            'tool_call_id' => $unexecutedCall['id'] ?? '',
                            'content' => DegradationDecision::UNEXECUTED_TOOL_RESULT,
                        ];
                    }

                    return $this->stopForWithheldTool(
                        $conversation,
                        $runId,
                        $currentStepId,
                        $toolCalls,
                        $toolResults,
                        $iteration,
                        $decision,
                    );
                }

                // Site 6: ToolInvocation around executeMetaTool in resumeSync().
                $toolActionId = null;
                if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                    $toolActionId = $this->runTraceRecorder->openAction(
                        $currentStepId,
                        ActionType::ToolInvocation,
                        $toolName,
                        $attemptGroupId,
                        null,
                        $toolCallId,
                    );
                }

                // The step the funnel brackets this call in; null when the
                // run is not checkpointed (the tool still runs, unbracketed).
                $checkpointStepRef = null;

                // 101-parallel-subagent-execution (US1, contracts §1): see
                // the identical check in run()'s own tool-call loop above.
                if (in_array($toolName, ['delegate_to_helper', 'assign_part'], true) && $batchDelegationResults !== null && array_key_exists($toolCallId, $batchDelegationResults)) {
                    $result = json_encode($batchDelegationResults[$toolCallId]);
                    $decoded = json_decode($result, true);
                } else {
                    if ($runId !== null && $currentStepId !== null) {
                        $checkpointStepRef = new StepRef($runId, $currentStepId, $iteration);
                        $result = app(CheckpointedToolExecutor::class)->execute(
                            $checkpointStepRef,
                            $toolCall,
                            fn () => $this->executeMetaTool($toolName, $arguments, $conversation, $runId),
                            $toolActionId,
                            $conversation,
                        );
                    } else {
                        $result = $this->executeMetaTool($toolName, $arguments, $conversation, $runId);
                    }
                    $decoded = json_decode($result, true);
                }

                // See the identical ask_user pause in run()'s tool-call loop.
                if (is_array($decoded) && !empty($decoded[self::REQUIRES_USER_INPUT])) {
                    $asked = $this->pauseSyncForQuestion(
                        $conversation,
                        $content ?: '',
                        $toolCalls,
                        $decoded,
                        $toolCall['id'] ?? '',
                        $toolActionId,
                        array_merge($toolResults, $this->laterBatchDelegationResults($toolCalls, $tcIndex, $batchDelegationResults)),
                        $iteration,
                        $runId,
                        $currentStepId,
                    );

                    if (is_array($asked)) {
                        return $asked;
                    }

                    $result = $asked;
                    $decoded = json_decode($result, true);
                }

                if (is_array($decoded) && !empty($decoded['__requires_confirmation'])) {
                    $confirmationType = $decoded['confirmation_type'] ?? 'api_call';

                    if ($confirmationType === 'declarative_memory') {
                        $pendingConfirmation = [
                            'tool_name' => 'propose_declarative_memory',
                            'confirmation_type' => 'declarative_memory',
                            'type' => $decoded['type'] ?? '',
                            'content' => $decoded['content'] ?? '',
                            'existingId' => $decoded['existingId'] ?? null,
                            'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                        ];

                        $confirmationPayload = [
                            'confirmation_type' => 'declarative_memory',
                            'type' => $decoded['type'] ?? '',
                            'content' => $decoded['content'] ?? '',
                            'existingId' => $decoded['existingId'] ?? null,
                            'expires_at' => $pendingConfirmation['expires_at'],
                        ];
                    } else {
                        // Default: execute_operation (api_call), or its
                        // scope_surface variant — see run()'s identical
                        // construction, immediately above the same
                        // relative point in that sibling method.
                        $pendingConfirmation = [
                            'tool_name' => 'execute_operation',
                            'confirmation_type' => $confirmationType,
                            'operationId' => $decoded['operationId'],
                            'method' => $decoded['method'],
                            'path' => $decoded['path'],
                            'arguments' => $decoded['parameters'] ?? [],
                            'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                        ];

                        $confirmationPayload = [
                            'confirmation_type' => $confirmationType,
                            'operationId' => $decoded['operationId'],
                            'method' => $decoded['method'],
                            'path' => $decoded['path'],
                            'arguments' => $decoded['parameters'] ?? [],
                            'expires_at' => $pendingConfirmation['expires_at'],
                        ];

                        if ($confirmationType === 'scope_surface') {
                            $pendingConfirmation['files_touched_so_far'] = $decoded['files_touched_so_far'] ?? [];
                            $pendingConfirmation['would_add'] = $decoded['would_add'] ?? null;
                            $pendingConfirmation['threshold'] = $decoded['threshold'] ?? null;

                            $confirmationPayload['files_touched_so_far'] = $pendingConfirmation['files_touched_so_far'];
                            $confirmationPayload['would_add'] = $pendingConfirmation['would_add'];
                            $confirmationPayload['threshold'] = $pendingConfirmation['threshold'];
                        } elseif ($confirmationType === 'git_commit') {
                            // See run()'s identical branch, immediately
                            // above the same relative point in that
                            // sibling method (126-git-operations-
                            // confirmation, US2).
                            $pendingConfirmation['files'] = $decoded['files'] ?? [];
                            $pendingConfirmation['diff_stat'] = $decoded['diff_stat'] ?? null;

                            $confirmationPayload['files'] = $pendingConfirmation['files'];
                            $confirmationPayload['diff_stat'] = $pendingConfirmation['diff_stat'];
                        } elseif ($confirmationType === 'git_publish') {
                            // See run()'s identical branch, immediately
                            // above the same relative point in that
                            // sibling method (126-git-operations-
                            // confirmation, US3).
                            $pendingConfirmation['remote'] = $decoded['remote'] ?? null;
                            $pendingConfirmation['branch'] = $decoded['branch'] ?? null;
                            $pendingConfirmation['pinned_head'] = $decoded['pinned_head'] ?? null;
                            $pendingConfirmation['remote_url_sanitized'] = $decoded['remote_url_sanitized'] ?? null;
                            $pendingConfirmation['commits_ahead'] = $decoded['commits_ahead'] ?? [];
                            $pendingConfirmation['creates_remote_branch'] = $decoded['creates_remote_branch'] ?? null;

                            $confirmationPayload['remote'] = $pendingConfirmation['remote'];
                            $confirmationPayload['branch'] = $pendingConfirmation['branch'];
                            $confirmationPayload['pinned_head'] = $pendingConfirmation['pinned_head'];
                            $confirmationPayload['remote_url_sanitized'] = $pendingConfirmation['remote_url_sanitized'];
                            $confirmationPayload['commits_ahead'] = $pendingConfirmation['commits_ahead'];
                            $confirmationPayload['creates_remote_branch'] = $pendingConfirmation['creates_remote_branch'];
                        } elseif ($confirmationType === 'git_branch') {
                            // See run()'s identical branch, immediately
                            // above the same relative point in that
                            // sibling method (126-git-operations-
                            // confirmation, US4).
                            $pendingConfirmation['branch_name'] = $decoded['branch_name'] ?? null;
                            $pendingConfirmation['start_point_resolved'] = $decoded['start_point_resolved'] ?? null;

                            $confirmationPayload['branch_name'] = $pendingConfirmation['branch_name'];
                            $confirmationPayload['start_point_resolved'] = $pendingConfirmation['start_point_resolved'];
                        } elseif ($confirmationType === 'git_rewrite_history') {
                            // See run()'s identical branch, immediately
                            // above the same relative point in that
                            // sibling method (126-git-operations-
                            // confirmation, US5).
                            $pendingConfirmation['commits_removed_from_branch'] = $decoded['commits_removed_from_branch'] ?? [];
                            $pendingConfirmation['uncommitted_changes_would_be_discarded'] = $decoded['uncommitted_changes_would_be_discarded'] ?? null;
                            $pendingConfirmation['discarded_paths'] = $decoded['discarded_paths'] ?? [];

                            $confirmationPayload['commits_removed_from_branch'] = $pendingConfirmation['commits_removed_from_branch'];
                            $confirmationPayload['uncommitted_changes_would_be_discarded'] = $pendingConfirmation['uncommitted_changes_would_be_discarded'];
                            $confirmationPayload['discarded_paths'] = $pendingConfirmation['discarded_paths'];
                        }
                    }

                    // Close the tool action as awaiting confirmation and store
                    // action_id in tool_data for the next resume (T029b).
                    if ($this->runTraceRecorder !== null && $toolActionId !== null) {
                        $this->runTraceRecorder->closeAction(
                            $toolActionId,
                            ActionOutcome::AwaitingConfirmation,
                        );
                    }

                    // The step stays open across the pause — its duration includes
                    // the human wait (FR-004), and the resuming process closes it
                    // with the wait portion recorded. Closing it here instead would
                    // leave a second pause in the same run with no wait_ms at all,
                    // since the resumed close would hit the terminal guard.
                    $assistantMessage = $this->storePausedTurn(
                        $conversation,
                        $content ?: '',
                        $toolCalls,
                        PauseKind::Confirmation,
                        $pendingConfirmation,
                        new PausedTurnContext(
                            pausedToolCallId: $toolCall['id'] ?? '',
                            pendingToolResults: array_merge($toolResults, $this->laterBatchDelegationResults($toolCalls, $tcIndex, $batchDelegationResults)),
                            iteration: $iteration,
                            runId: $runId,
                            stepId: $currentStepId,
                            actionId: $toolActionId,
                        ),
                    );

                    return [
                        'status' => 'confirmation_required',
                        'content' => $content ?: '',
                        'message_id' => $assistantMessage->id,
                        'confirmation' => $confirmationPayload,
                    ];
                }

                // Close tool action on normal completion. Feature 111 (US1):
                // record the page/text envelope (JSON) as the action content
                // so the consulted-source manifest (T014) can read source.url.
                if ($this->runTraceRecorder !== null && $toolActionId !== null) {
                    $actionContent = ($toolName === 'execute_operation' && ($arguments['operationId'] ?? '') === self::PAGE_TEXT_OPERATION_ID)
                        ? $result
                        : null;
                    $refusedAsk = $toolName === 'ask_user' ? QuestionRefusal::fromToolResult($decoded) : null;
                    if ($refusedAsk !== null) {
                        $this->runTraceRecorder->closeAction(
                            $toolActionId,
                            ActionOutcome::Failure,
                            $refusedAsk->actionFailureReason(),
                            $refusedAsk->snapshot($arguments, now()),
                        );
                    } else {
                        $this->runTraceRecorder->closeAction($toolActionId, ActionOutcome::Success, null, $actionContent);
                    }
                }

                // C4: the call is completed with its result (a pause
                // marker returns early above, so this is reached only
                // for an executed call). The batch path already
                // recorded its members in resolveDelegateToHelperBatchResults.
                if ($checkpointStepRef !== null) {
                    app(CheckpointedToolExecutor::class)->recordCompleted($checkpointStepRef, $toolCallId, $decoded);
                }

                // Tool executed (not a confirmation pause) — record its outcome.
                $this->recordToolMetric($conversation, $attemptGroupId, $toolName, $decoded);

                // Site 8: ContextReshape around condenseToolResult in resumeSync().
                $condenseActionId = null;
                $toolResultEntry = $this->condenseToolResult($result, $conversation->id, $toolName);
                $condenseMethod = $toolResultEntry['method'] ?? null;
                if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                    $condenseActionId = $this->runTraceRecorder->openAction(
                        $currentStepId,
                        ActionType::ContextReshape,
                        $condenseMethod ?? 'passthrough',
                        null,
                    );
                }
                if ($this->runTraceRecorder !== null && $condenseActionId !== null) {
                    $this->runTraceRecorder->closeAction($condenseActionId, ActionOutcome::Success);
                }

                $toolResults[] = [
                    'tool_call_id' => $toolCall['id'] ?? '',
                    'content' => $toolResultEntry['content'],
                ] + array_filter($toolResultEntry, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed']), ARRAY_FILTER_USE_KEY);
            }

            // Store the assistant message with tool data, then commit and
            // close the step before the next iteration opens its own.
            app(FaultInjector::class)->reach('before_step_message');
            $assistantMessage = Message::create([
                'conversation_id' => $conversation->id,
                'content' => $content ?: '',
                'role' => 'assistant',
                'user' => $conversation->character,
                'responseTime' => 0,
                'tool_data' => [
                    'tool_calls' => $toolCalls,
                    'tool_results' => $toolResults,
                    'iteration' => $iteration,
                    'pending_confirmation' => null,
                ],
            ]);
            app(FaultInjector::class)->reach('after_step_message');

            if ($this->runTraceRecorder !== null && $runId !== null && $currentStepId !== null) {
                // C5: the step is committed — naming the assistant message
                // that holds its tool_results — before it closes.
                $this->checkpoint(fn () => app(RunCheckpoint::class)->commitStep($runId, $currentStepId, $assistantMessage->id));
                $this->runTraceRecorder->closeStep(
                    $currentStepId,
                    RunEndState::Completed,
                );
                $currentStepId = null;
            }

            // Open a new step for the next iteration.
            if ($this->runTraceRecorder !== null && $runId !== null) {
                $currentStepId = $this->runTraceRecorder->openStep(
                    $runId,
                    null, // position auto-assigned
                    $attemptGroupId,
                );
            }

            // C1: the new step is checkpointed open, carrying its loop
            // iteration.
            if ($runId !== null && $currentStepId !== null) {
                $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $currentStepId, $iteration + 1));
            }
        }
    }

    /**
     * Apply context window trimming to the canonical message array.
     * Inserts between buildMessagesPayload() and formatMessages() — the single shared seam.
     *
     * The trimmed array is used only for the request payload; the stored transcript is untouched.
     *
     * @param Conversation $conversation The conversation context.
     * @param array $messages Canonical OpenAI-shaped message array from buildMessagesPayload().
     * @param DegradationDecision|null $decision The governing degradation decision for this
     *        response, resolved once by the caller via DegradationGate::forRun() — when
     *        'reduced', resolves the effective model and scales the history budget
     *        (085-graceful-degradation, research.md D4/D5).
     * @return array Trimmed canonical message array.
     */
    private function applyContextWindowTrim(Conversation $conversation, array $messages, ?string $attemptGroupId = null, ?DegradationDecision $decision = null): array
    {
        // A rung's substitute_server_id, when set, must govern here too —
        // not only at dispatch (callLlmSync()/dispatchStreamRequest()) —
        // since the token estimator below is resolved from whichever
        // provider is about to actually receive the request; trimming
        // against the wrong provider's tokenizer would silently mis-size
        // the budget (085-graceful-degradation, research.md D4a).
        $server = $decision?->effectiveServerId !== null
            ? (Server::find($decision->effectiveServerId) ?? $conversation->server)
            : $conversation->server;
        $providerType = $server !== null
            ? ($conversation->provider_override ?? $server->provider_type)
            : $conversation->effectiveProviderType;

        // Resolve the provider and build the estimator closure.
        $provider = $this->providerRegistry->resolveByType($providerType, $server);
        $model = $decision?->effectiveModel ?? $conversation->model;
        $estimator = fn (string $text) => $provider->countTokens($text, $model);

        /** @var \ClarionApp\LlmClient\ValueObjects\ContextManagementOutcome $outcome */
        $outcome = new ContextManagementOutcome(
            contextCapacity: 0,
            historyBudget: 0,
            tokensBefore: 0,
            tokensAfter: 0,
            model: null,
            providerType: null,
        );

        // The degradation ladder's history_budget_ratio lever
        // (085-graceful-degradation, research.md D5): resolve the
        // ordinary model-aware budget first, then scale it by the
        // governing rung's ratio — never a second trimming algorithm,
        // only a different number handed to the existing one. Composes
        // correctly with a simultaneously-substituted model because
        // $model above is already the substitute's, so the budget being
        // scaled here is the substitute's own, not the original model's.
        $historyBudgetOverride = null;
        if ($decision !== null && $decision->historyBudgetRatio !== null) {
            $overrideSystemEstimate = 0;
            if (!empty($messages) && ($messages[0]['role'] ?? null) === 'system') {
                $overrideSystemEstimate = $estimator((string) ($messages[0]['content'] ?? ''));
            }
            $ordinaryHistoryBudget = $this->contextWindowBudgeter->resolveHistoryBudget($model, $providerType, $overrideSystemEstimate);
            $historyBudgetOverride = (int) bcmul((string) $ordinaryHistoryBudget, (string) $decision->historyBudgetRatio, 0);
        }

        // Try condensation first if available, then fall back to trimming
        if ($this->conversationCondenser) {
            $result = $this->conversationCondenser->condenseOrTrim(
                $messages,
                $model,
                $providerType,
                $estimator,
                $conversation->id,
                $historyBudgetOverride,
                $server,
                $outcome
            );
        } else {
            $result = $this->contextWindowBudgeter->trim(
                $messages,
                $model,
                $providerType,
                $estimator,
                $conversation->id,
                $outcome,
                $historyBudgetOverride,
            );
        }

        // Record context management metrics (fire-and-forget, never throws).
        if ($this->metricsRecorder !== null) {
            $this->recordContextManagementMetric(
                $conversation,
                $attemptGroupId,
                $outcome
            );
        }

        return $result;
    }

    /**
     * Format messages using MessageFormatter for the conversation's effective provider type.
     * Uses provider_override if set, otherwise falls back to server provider_type.
     */
    private function formatMessages(Conversation $conversation, array $messages): array
    {
        // A bound conversation's instructions are appended onto the raw
        // messages array's own system-role entry BEFORE provider
        // formatting — never only onto the post-formatting $formatted['system']
        // result. MessageFormatter's OpenAI/LlamaCpp pass-through branch
        // always returns an empty 'system' string and keeps the system
        // message inline in 'messages', so appending only after
        // formatForProvider() would silently drop the bound instructions
        // for those provider families (090-agent-version-binding, T027).
        $definition = $this->agentDefinitionResolver->effectiveDefinitionFor($conversation);
        if ($definition !== null) {
            $messages = $this->appendBoundInstructions($messages, $definition->instructions);
        }

        $providerType = $conversation->effectiveProviderType;
        return $this->messageFormatter->formatForProvider($messages, $providerType);
    }

    /**
     * Appends a bound agent version's instructions onto the first
     * system-role entry in $messages, or prepends a new one if none exists
     * (matching buildMessagesPayload()'s own convention of always placing
     * its system entry first when present). No-op when $instructions is
     * effectively absent from the caller's perspective — callers only
     * invoke this when a bound AgentDefinition was actually resolved.
     */
    private function appendBoundInstructions(array $messages, string $instructions): array
    {
        foreach ($messages as $index => $message) {
            $role = is_array($message) ? ($message['role'] ?? null) : ($message->role ?? null);
            if ($role === 'system') {
                if (is_array($message)) {
                    $messages[$index]['content'] = ($message['content'] ?? '') . "\n\n" . $instructions;
                } else {
                    $messages[$index]->content = ($message->content ?? '') . "\n\n" . $instructions;
                }

                return $messages;
            }
        }

        array_unshift($messages, ['role' => 'system', 'content' => $instructions]);

        return $messages;
    }

    /**
     * Format tools using ToolFormatter for the conversation's effective provider type.
     * Uses provider_override if set, otherwise falls back to server provider_type.
     */
    private function formatTools(Conversation $conversation, array $tools): array
    {
        $providerType = $conversation->effectiveProviderType;
        return $this->toolFormatter->formatForProvider($tools, $providerType);
    }

    /**
     * Make a synchronous (non-streaming) LLM API call.
     * Delegates to the resolved provider based on the conversation's effective provider type.
     */
    private function callLlmSync(
        Conversation $conversation,
        array $messages,
        array $tools,
        string $system = '',
        ?string $responseFormat = null,
        ?string $modelOverride = null,
        ?string $serverIdOverride = null,
    ): array {
        // A rung's substitute_server_id, when set, must actually change
        // dispatch (085-graceful-degradation, research.md D4a) — a
        // since-deleted substitute falls back to the conversation's own
        // server, never throws, matching DegradationGate::forRun()'s own
        // tolerance for a since-deleted governing rung (research.md D3).
        $server = $serverIdOverride !== null
            ? (Server::find($serverIdOverride) ?? $conversation->server)
            : $conversation->server;
        if (!$server) {
            throw new \RuntimeException('No LLM server configured');
        }

        // Re-derived from the RESOLVED $server, not $conversation->server —
        // Conversation::effectiveProviderType is always anchored to the
        // conversation's own server, which would silently ignore a
        // substitute server naming a different provider family.
        $providerType = $conversation->provider_override ?? $server->provider_type;
        $provider = $this->providerRegistry->resolveByType($providerType, $server);

        // Use the degradation ladder's substitute model, then the
        // provider-specific default model when the conversation names none.
        $model = $modelOverride ?? $conversation->model;
        if ($model === null) {
            $model = config('llm-client.providers.' . $providerType->value . '.default_model');
        }

        $options = [
            'model' => $model,
            'temperature' => 1.0,
        ];

        // Pass system prompt for providers that support it (Anthropic)
        if ($system !== '') {
            $options['system'] = $system;
        }

        // Pass response_format for JSON mode support
        if (isset($responseFormat) && $responseFormat !== null) {
            $options['response_format'] = $responseFormat;
        }

        // The run being driven (restored around an in-process helper) shows a
        // sign of life while the model call is in flight; no run, no beat.
        $runId = \Illuminate\Support\Facades\Context::get('run_id');
        if (!is_string($runId) || $runId === '') {
            return $provider->chat($messages, $tools, $options);
        }

        return app(ActionLiveness::class)->during($runId, fn () => $provider->chat($messages, $tools, $options));
    }

    /**
     * @param array $withheld Tool names to exclude from the returned payload —
     *        the degradation ladder's governing rung, if any
     *        (085-graceful-degradation, research.md D6). Additive, default
     *        [] — every existing call site continues to receive the full,
     *        unfiltered tool set when no reduction applies.
     * @param ?Conversation $conversation 103-manager-agent (Grounding note
     *        item 6, research.md D1/D2): when given and
     *        $conversation->channel === 'managed-task', plan_parts/
     *        assign_part are appended -- a manager's own helper
     *        conversations (channel = 'agent-delegation') and every
     *        ordinary interactive conversation never see them. Optional
     *        and defaulted to null so call sites outside the four
     *        run()/resumeSync() entry points remain unaffected.
     */
    public function buildToolsPayload(array $withheld = [], ?Conversation $conversation = null): array
    {
        $tools = [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'list_applications',
                    'description' => 'List all available API applications/packages that can be interacted with. Call this first to discover what applications are available.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => new \stdClass(),
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'execute_operation',
                    'description' => 'Execute an API operation. Pass the operationId from search_operations and a structured parameters object with optional "path", "query", and "body" sub-objects containing the respective parameters.',
                    'parameters' => $this->buildExecuteOperationSchema(),
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'search_operations',
                    'description' => 'Search API operations by natural language intent. Returns ranked results with operation IDs, summaries, methods, paths, and parameter schemas.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => [
                                'type' => 'string',
                                'description' => 'Natural language description of what you want to do (e.g., "create a contact", "list tasks")',
                            ],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'memory_create',
                    'description' => 'Create or update an entry in the memory store. Supports three scopes: scratch (ephemeral, discarded after this turn), short_term (persists across turns in this session), long_term (persists across sessions with LRU eviction).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'scope' => [
                                'type' => 'string',
                                'enum' => ['scratch', 'short_term', 'long_term'],
                                'description' => 'Memory scope: scratch (per-turn), short_term (per-session), long_term (persistent)',
                            ],
                            'key' => [
                                'type' => 'string',
                                'description' => 'Optional key for direct lookup (max 64 chars). Auto-generated UUID if omitted.',
                            ],
                            'content' => [
                                'type' => 'string',
                                'description' => 'The content to store',
                            ],
                        ],
                        'required' => ['scope', 'content'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'memory_read',
                    'description' => 'Read a memory entry by key or UUID. Updates last_accessed_at for LRU tracking.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'scope' => [
                                'type' => 'string',
                                'enum' => ['scratch', 'short_term', 'long_term'],
                                'description' => 'Memory scope',
                            ],
                            'identifier' => [
                                'type' => 'string',
                                'description' => 'Entry key or UUID',
                            ],
                        ],
                        'required' => ['scope', 'identifier'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'memory_search',
                    'description' => 'Search memory entries within a scope. Supports key_prefix (prefix match on key) and content (full-text search) modes.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'scope' => [
                                'type' => 'string',
                                'enum' => ['scratch', 'short_term', 'long_term'],
                                'description' => 'Memory scope',
                            ],
                            'query' => [
                                'type' => 'string',
                                'description' => 'Search query string',
                            ],
                            'mode' => [
                                'type' => 'string',
                                'enum' => ['key_prefix', 'content'],
                                'description' => 'Search mode: key_prefix (default) or content',
                            ],
                            'limit' => [
                                'type' => 'integer',
                                'description' => 'Maximum results (default 20, max 100)',
                            ],
                        ],
                        'required' => ['scope', 'query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'memory_delete',
                    'description' => 'Delete a memory entry by key or UUID.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'scope' => [
                                'type' => 'string',
                                'enum' => ['scratch', 'short_term', 'long_term'],
                                'description' => 'Memory scope',
                            ],
                            'identifier' => [
                                'type' => 'string',
                                'description' => 'Entry key or UUID',
                            ],
                        ],
                        'required' => ['scope', 'identifier'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'propose_declarative_memory',
                    'description' => 'Propose a new declarative memory (fact, preference, or rule) to the user for confirmation. Nothing is persisted until the user explicitly confirms. Use this when you infer a new fact or preference about the user, or when you want to suggest a behavioral rule.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => [
                                'type' => 'string',
                                'enum' => ['fact', 'preference', 'rule'],
                                'description' => 'Type of declarative memory: fact (objective information), preference (user preference), or rule (binding behavioral constraint)',
                            ],
                            'content' => [
                                'type' => 'string',
                                'description' => 'The content to propose (e.g., "User prefers dark mode", "Always confirm before destructive actions")',
                            ],
                            'existingId' => [
                                'type' => 'string',
                                'description' => 'Optional: UUID of an existing entry to update (for inferred updates). Omit for new entries.',
                            ],
                        ],
                        'required' => ['type', 'content'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'handoff_to_agent',
                    'description' => 'Hand this conversation off to a different agent that is better suited to continue it. The receiving agent takes over from this point forward, governed solely by its own permissions — the user is told plainly that the handoff happened. Use this when the current request would be better served by a different, specific agent you know the id of.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'agent_id' => [
                                'type' => 'string',
                                'description' => 'The id of the agent to hand this conversation off to.',
                            ],
                        ],
                        'required' => ['agent_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'delegate_to_helper',
                    'description' => 'Hand a self-contained piece of work to one of your assigned helpers. State exactly what is needed and what context applies — the helper sees only what you state here, nothing else from this conversation. Waits for the helper\'s outcome (success, partial result, or failure) before returning. Use this for a bounded task a narrower, specialized helper is better suited to carry out on your behalf, not to hand off the whole conversation (use handoff_to_agent for that).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'helper_agent_id' => [
                                'type' => 'string',
                                'description' => 'The id of one of your own assigned helpers (see the Known Helpers section, if present). Delegating to any other agent is refused.',
                            ],
                            'task' => [
                                'type' => 'string',
                                'description' => 'What is needed — the self-contained statement of work for the helper to carry out.',
                            ],
                            'context' => [
                                'type' => 'string',
                                'description' => 'Optional. The specific context the helper needs to carry out the task. Only what you include here is visible to the helper — nothing else from this conversation crosses the boundary.',
                            ],
                        ],
                        'required' => ['helper_agent_id', 'task'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'ask_user',
                    'description' => 'Pause this task and ask the user a question. The task resumes when the user answers, or when the question expires or is withdrawn; the outcome is returned as this tool\'s result. Offer up to 10 choices when the answer is one of a known set; the user may always answer in their own words. Only one question can be pending in a conversation at a time. Decide per question what happens if the user does not answer in time: by default work stops until they answer; set if_unanswered to proceed_on_assumption and state the answer you will assume (assumed_choices or assumed_text) only when the question has a safe default. Mark questions that gate spending, deleting, sending or other real-world consequences as consequential — those can never proceed on an assumption.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => [
                                'type' => 'string',
                                'description' => 'The question to ask, in plain text.',
                            ],
                            'choices' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                                'maxItems' => 10,
                                'description' => 'Optional choices, shown numbered from 1.',
                            ],
                            'allow_multiple' => [
                                'type' => 'boolean',
                                'description' => 'Whether several choices may be selected. Requires choices.',
                            ],
                            'if_unanswered' => [
                                'type' => 'string',
                                'enum' => ['proceed_on_assumption', 'stop'],
                                'description' => 'What happens if no answer arrives in time. Default: stop (or proceed_on_assumption when an assumed answer is given).',
                            ],
                            'assumed_choices' => [
                                'type' => 'array',
                                'items' => ['type' => 'integer'],
                                'description' => 'The choice number(s) to assume if unanswered. Exactly one unless allow_multiple.',
                            ],
                            'assumed_text' => [
                                'type' => 'string',
                                'description' => 'The free-text answer to assume if unanswered, read exactly as if the user had typed it. Use instead of assumed_choices.',
                            ],
                            'consequential' => [
                                'type' => 'boolean',
                                'description' => 'True when the answer gates an action with real-world consequences. A consequential question always stops if unanswered.',
                            ],
                            'wait_minutes' => [
                                'type' => 'integer',
                                'description' => 'How long to wait for an answer. Brought within the installation\'s minimum and maximum.',
                            ],
                        ],
                        'required' => ['question'],
                    ],
                ],
            ],
        ];

        // 103-manager-agent (US1, contracts/manager-agent-meta-tools.md
        // §1/§2, research.md D1): only inside the manager's own dedicated
        // conversation -- never inside a helper's own conversation, and
        // never in an ordinary interactive conversation.
        if ($conversation !== null && $conversation->channel === 'managed-task') {
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => 'plan_parts',
                    'description' => 'Break the task into one or more distinct, self-contained parts, each assignable to a single helper. If the task genuinely does not need splitting, call this with exactly one part covering the whole task rather than inventing an artificial subdivision. May be called again later if you discover the task needs further breakdown — new parts are added, existing parts are never removed or renumbered.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'parts' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'description' => [
                                            'type' => 'string',
                                            'description' => 'What is needed for this part — self-contained enough to hand to a helper as its task.',
                                        ],
                                    ],
                                    'required' => ['description'],
                                ],
                                'minItems' => 1,
                            ],
                        ],
                        'required' => ['parts'],
                    ],
                ],
            ];

            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => 'assign_part',
                    'description' => 'Assign one part of the task to one of your assigned helpers — for a first attempt, a correction (send back to the same helper stating what was wrong), or a reassignment (send to a different helper after the first could not complete it). State exactly what is needed and what context applies, same as delegating any bounded task — the helper sees only what you state here. Refused if this part is already accepted, or already has an assignment outstanding.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'part_id' => [
                                'type' => 'string',
                                'description' => 'The part being assigned (from plan_parts).',
                            ],
                            'helper_agent_id' => [
                                'type' => 'string',
                                'description' => 'The id of one of your own assigned helpers.',
                            ],
                            'task' => [
                                'type' => 'string',
                                'description' => 'What is needed. For a correction, state specifically what was wrong with the prior attempt.',
                            ],
                            'context' => [
                                'type' => 'string',
                                'description' => 'Optional. For a correction, include the prior attempt\'s own output so the helper can see what to fix — nothing carries over automatically.',
                            ],
                        ],
                        'required' => ['part_id', 'helper_agent_id', 'task'],
                    ],
                ],
            ];

            // 103-manager-agent (US2, contracts/manager-agent-meta-tools.md
            // §3): verbatim schema, gated identically to plan_parts/
            // assign_part above.
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => 'accept_part',
                    'description' => 'Mark a part done because its most recent result actually satisfies what was asked. Only call this after reviewing the result — do not accept a part that is incomplete, incorrect, or off-task; use assign_part again instead to request a correction.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'part_id' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => ['part_id'],
                    ],
                ],
            ];

            // 103-manager-agent (US5, contracts/manager-agent-meta-tools.md
            // §4): verbatim schema, gated identically to plan_parts/
            // assign_part/accept_part above.
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => 'report_shortfall',
                    'description' => 'Report that a part cannot be completed — after reassignment to another suitable helper was tried and also fell short, or was not possible, and adapting the part\'s scope was not workable either. This closes the part; its shortfall will be named honestly in the final response rather than presented as done.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'part_id' => [
                                'type' => 'string',
                            ],
                            'reason' => [
                                'type' => 'string',
                                'description' => 'A specific, honest account of why this part could not be completed — named in the final response verbatim or near-verbatim.',
                            ],
                        ],
                        'required' => ['part_id', 'reason'],
                    ],
                ],
            ];

            // 103-manager-agent (US3, contracts/manager-agent-meta-tools.md
            // §5): verbatim schema, gated identically to plan_parts/
            // assign_part/accept_part/report_shortfall above.
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => 'finalize_task',
                    'description' => 'Conclude the managed task and deliver the final response — a single, coherent answer to the original task, not a list of separate worker outputs. Every part must be accepted or reported as a shortfall before you can finalize; if any part conflicts with another (e.g. contradictory conclusions), name the conflict in the response rather than silently picking one.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'final_response' => [
                                'type' => 'string',
                                'description' => 'The single coherent answer to the original task.',
                            ],
                            'shortfall_note' => [
                                'type' => 'string',
                                'description' => 'Optional. Required if any part is reported_as_shortfall — a plain, specific account of what fell short and why.',
                            ],
                        ],
                        'required' => ['final_response'],
                    ],
                ],
            ];
        }

        // 108-shared-task-workspace (US1, contracts/task-workspace-meta-tool.md
        // §1, research.md D5): gated on resolveManagedTaskIdForConversation()
        // returning non-null -- deliberately NOT the channel === 'managed-task'
        // gate the 103 block above uses. This widens the audience to every
        // helper conversation nested under a managed task's tree (any
        // nesting depth), not only the manager's own conversation
        // (mutation-checklist row 9's own named risk -- reusing the
        // manager-only gate here would silently exclude every helper).
        if ($conversation !== null && $this->taskWorkspaceQuery->resolveManagedTaskIdForConversation($conversation->id) !== null) {
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => 'record_task_note',
                    'description' => 'Add a finding, decision, or open question to this task\'s shared workspace, visible to every other agent currently working on the same task. Use it to record something teammates should not have to re-derive themselves — do not use it for your own private scratch work. Entries cannot be edited or removed once written; if you change your mind, record a new entry rather than trying to correct an old one.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'content' => [
                                'type' => 'string',
                                'description' => 'The finding, decision, or open question, written so a teammate with no other context can understand it.',
                            ],
                        ],
                        'required' => ['content'],
                    ],
                ],
            ];
        }

        if (empty($withheld)) {
            return $tools;
        }

        return array_values(array_filter(
            $tools,
            fn (array $tool) => !in_array($tool['function']['name'] ?? null, $withheld, true),
        ));
    }

    /**
     * Build the execute_operation tool parameters schema.
     *
     * The schema is deliberately generic. One execute_operation tool serves every
     * operation in a turn, so it cannot describe any single operation's parameters
     * without misdescribing all the others. Per-operation schemas reach the LLM
     * through the "Known Operations" prompt section and search_operations results
     * instead; this schema only fixes the {path, query, body} envelope.
     *
     * @return array The parameters schema for execute_operation
     */
    private function buildExecuteOperationSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'operationId' => [
                    'type' => 'string',
                    'description' => 'The operationId from search_operations',
                ],
                'parameters' => [
                    'type' => 'object',
                    'description' => 'Operation parameters as a structured object with optional path, query, and body sub-objects. Use the parameter schema given for this operationId in the Known Operations section or in the search_operations results.',
                    'properties' => [
                        'path' => [
                            'type' => 'object',
                            'description' => 'Path parameters for URL substitution (e.g., {"id": "123"} for /contacts/{id})',
                            'properties' => new \stdClass(),
                            'additionalProperties' => true,
                        ],
                        'query' => [
                            'type' => 'object',
                            'description' => 'Query string parameters (e.g., {"search": "john", "page": "1"})',
                            'properties' => new \stdClass(),
                            'additionalProperties' => true,
                        ],
                        'body' => [
                            'type' => 'object',
                            'description' => 'Request body fields for POST/PUT/PATCH operations',
                            'properties' => new \stdClass(),
                            'additionalProperties' => true,
                        ],
                    ],
                ],
            ],
            'required' => ['operationId'],
        ];
    }

    /**
     * Count a model call that was made and never answered (its worker died
     * mid-call): the provider reports nothing for it, so its input, the
     * payload the call would have carried, is recorded once as an estimate
     * (output estimated as empty). Fire-and-forget: never throws.
     */
    public function recordLostModelCall(Conversation $conversation, string $runId): void
    {
        if ($this->metricsRecorder === null) {
            return;
        }

        try {
            $formatted = $this->formatMessages($conversation, $this->buildMessagesPayload($conversation, $runId));
            $this->metricsRecorder->recordUsage(
                conversationId: $conversation->id,
                userId: (string) $conversation->user_id,
                attemptGroupId: (string) Str::uuid(),
                providerUsage: [],
                inputText: $this->concatMessageText($formatted['messages']),
                outputText: '',
                model: $conversation->model,
                providerType: $conversation->effectiveProviderType?->value,
                agentId: $conversation->character ?: null,
            );
        } catch (\Throwable $e) {
            Log::warning('AgentLoopService: a lost model call could not be counted', [
                'run_id' => $runId,
                'error' => get_class($e),
            ]);
        }
    }

    /**
     * Record LLM usage for a completed request (fire-and-forget; never throws).
     *
     * @param array $response  Unified LLM response (may include a 'usage' key)
     * @param array $messages  The formatted request messages, for estimation fallback
     */
    private function recordUsageMetric(Conversation $conversation, string $attemptGroupId, array $response, array $messages): void
    {
        if ($this->metricsRecorder === null) {
            return;
        }

        $this->metricsRecorder->recordUsage(
            conversationId: $conversation->id,
            userId: (string) $conversation->user_id,
            attemptGroupId: $attemptGroupId,
            providerUsage: $response['usage'] ?? [],
            inputText: $this->concatMessageText($messages),
            outputText: $response['choices'][0]['message']['content'] ?? '',
            model: $conversation->model,
            providerType: $conversation->effectiveProviderType?->value,
            agentId: $conversation->character ?: null,
        );
    }

    /**
     * Record the outcome of a single tool invocation (fire-and-forget; never throws).
     *
     * Success/failure is derived from the decoded tool result: meta tools signal
     * failure by returning a JSON payload containing an "error" key.
     *
     * @param mixed $decoded  The json_decode()'d tool result
     */
    private function recordToolMetric(Conversation $conversation, string $attemptGroupId, string $toolName, mixed $decoded): void
    {
        if ($this->metricsRecorder === null) {
            return;
        }

        $error = (is_array($decoded) && isset($decoded['error'])) ? (string) $decoded['error'] : null;

        $this->metricsRecorder->recordToolInvocation(
            conversationId: $conversation->id,
            userId: (string) $conversation->user_id,
            attemptGroupId: $attemptGroupId,
            toolName: $toolName,
            success: $error === null,
            failureCategory: $error === null ? null : ToolFailureCategory::fromErrorMessage($error),
            agentId: $conversation->character ?: null,
        );
    }

    /**
     * Record context management outcome (fire-and-forget; never throws).
     *
     * Skipped entirely when the `context_management_metrics.enabled` config
     * flag is false, or when the MetricsRecorder is not injected.
     */
    private function recordContextManagementMetric(Conversation $conversation, ?string $attemptGroupId, ContextManagementOutcome $outcome): void
    {
        if ($this->metricsRecorder === null) {
            return;
        }

        if (!(config('llm-client.context_management_metrics.enabled', true))) {
            return;
        }

        $this->metricsRecorder->recordContextManagement(
            conversationId: $conversation->id,
            userId: (string) $conversation->user_id,
            attemptGroupId: $attemptGroupId,
            outcome: $outcome,
        );
    }

    /**
     * Concatenate message text for token estimation. Non-string content
     * (e.g. multimodal parts) contributes nothing to the character count.
     */
    private function concatMessageText(array $messages): string
    {
        return implode("\n", array_map(
            fn ($m) => is_string($m['content'] ?? null) ? $m['content'] : '',
            $messages
        ));
    }

    public function executeMetaTool(string $toolName, array $arguments, Conversation $conversation, ?string $runId = null, bool $unattended = false): string
    {
        return match ($toolName) {
            'list_applications' => $this->handleListApplications(),
            'execute_operation' => $this->handleExecuteOperation($arguments, $conversation, $runId, $unattended),
            'search_operations' => $this->handleSearchOperations($arguments, $conversation),
            'memory_create' => $this->handleMemoryCreate($arguments, $conversation),
            'memory_read' => $this->handleMemoryRead($arguments, $conversation),
            'memory_search' => $this->handleMemorySearch($arguments, $conversation),
            'memory_delete' => $this->handleMemoryDelete($arguments, $conversation),
            'propose_declarative_memory' => $this->handleProposeDeclarativeMemory($arguments, $conversation),
            'handoff_to_agent' => $this->handleHandoffToAgent($arguments, $conversation),
            'delegate_to_helper' => $this->handleDelegateToHelper($arguments, $conversation),
            'plan_parts' => $this->handlePlanParts($arguments, $conversation),
            'assign_part' => $this->handleAssignPart($arguments, $conversation),
            'accept_part' => $this->handleAcceptPart($arguments, $conversation),
            'report_shortfall' => $this->handleReportShortfall($arguments, $conversation),
            'finalize_task' => $this->handleFinalizeTask($arguments, $conversation),
            'record_task_note' => $this->handleRecordTaskNote($arguments, $conversation),
            'ask_user' => $this->handleAskUser($arguments, $conversation, $unattended),
            default => json_encode(['error' => "Unknown tool: {$toolName}"]),
        };
    }

    /**
     * The checks an `ask_user` call gets before any pause. An ask nobody
     * could answer, or an invalid question, is refused here, and the refusal
     * is the call's result. A valid one comes back as a marker carrying the
     * normalized question; the pause site that receives it opens the
     * question and suspends the run.
     */
    private function handleAskUser(array $arguments, Conversation $conversation, bool $unattended): string
    {
        $refusal = $this->askReachabilityRefusal($conversation, $unattended)
            ?? (new AgentQuestionValidator())->validate($arguments);

        if ($refusal instanceof QuestionRefusal) {
            return $refusal->toToolResult();
        }

        return json_encode(
            [self::REQUIRES_USER_INPUT => true] + $refusal->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Why nobody can be asked from $conversation, or null when its user can
     * be. Only a user-facing conversation on a channel that can deliver a
     * question, in a run someone is attending, can pause to ask.
     *
     * A delegated helper runs inside its caller's tool call and cannot
     * pause; when the root conversation of its delegation chain is already
     * waiting on its user, it is told so, since that is the question it
     * would have to wait behind.
     */
    private function askReachabilityRefusal(Conversation $conversation, bool $unattended): ?QuestionRefusal
    {
        return app(\ClarionApp\LlmClient\Services\UserReachability::class)->refusal($conversation, $unattended);
    }

    private function handleMemoryCreate(array $arguments, Conversation $conversation): string
    {
        if ($this->memoryService === null) {
            return json_encode(['error' => 'Memory service not available']);
        }

        $scopeValue = $arguments['scope'] ?? '';
        $scope = MemoryScope::tryFrom($scopeValue);
        if (!$scope) {
            return json_encode(['error' => 'Invalid scope. Must be scratch, short_term, or long_term']);
        }

        $content = $arguments['content'] ?? '';
        if ($content === '') {
            return json_encode(['error' => 'content is required']);
        }

        $key = $arguments['key'] ?? null;
        $agent_id = $conversation->character ?? $conversation->id;
        $user_id = $conversation->user_id;
        $conversation_id = $conversation->id;

        // For scratch scope, turn_id is required - use current iteration
        $turn_id = $arguments['turn_id'] ?? null;

        try {
            $entry = $this->memoryService->create(
                $scope,
                $agent_id,
                $user_id,
                $conversation_id,
                $turn_id,
                $key,
                $content
            );

            return json_encode([
                'id' => $entry->id,
                'key' => $entry->key,
                'scope' => $entry->scope->value,
                'created' => true,
            ]);
        } catch (\Throwable $e) {
            return json_encode(['error' => $e->getMessage()]);
        }
    }

    private function handleMemoryRead(array $arguments, Conversation $conversation): string
    {
        if ($this->memoryService === null) {
            return json_encode(['error' => 'Memory service not available']);
        }

        $scopeValue = $arguments['scope'] ?? '';
        $scope = MemoryScope::tryFrom($scopeValue);
        if (!$scope) {
            return json_encode(['error' => 'Invalid scope']);
        }

        $identifier = $arguments['identifier'] ?? '';
        if ($identifier === '') {
            return json_encode(['error' => 'identifier is required']);
        }

        $agent_id = $conversation->character ?? $conversation->id;

        $entry = $this->memoryService->read($scope, $agent_id, $identifier);
        if (!$entry) {
            return json_encode(['found' => false, 'error' => 'Entry not found']);
        }

        return json_encode([
            'id' => $entry->id,
            'key' => $entry->key,
            'scope' => $entry->scope->value,
            'content' => $entry->content,
            'created_at' => $entry->created_at?->toIso8601String(),
            'updated_at' => $entry->updated_at?->toIso8601String(),
        ]);
    }

    private function handleMemorySearch(array $arguments, Conversation $conversation): string
    {
        if ($this->memoryService === null) {
            return json_encode(['error' => 'Memory service not available']);
        }

        $scopeValue = $arguments['scope'] ?? '';
        $scope = MemoryScope::tryFrom($scopeValue);
        if (!$scope) {
            return json_encode(['error' => 'Invalid scope']);
        }

        $query = $arguments['query'] ?? '';
        if ($query === '') {
            return json_encode(['error' => 'query is required']);
        }

        $mode = $arguments['mode'] ?? 'key_prefix';
        $limit = (int) ($arguments['limit'] ?? config('llm-client.memory.search_default_limit', 20));

        $agent_id = $conversation->character ?? $conversation->id;

        $entries = $this->memoryService->search($scope, $agent_id, $query, $mode, $limit);

        $results = array_map(function ($entry) {
            return [
                'id' => $entry->id,
                'key' => $entry->key,
                'scope' => $entry->scope->value,
                'content' => $entry->content,
                'last_accessed_at' => $entry->last_accessed_at?->toIso8601String(),
            ];
        }, $entries);

        return json_encode(['results' => $results, 'count' => count($results)]);
    }

    private function handleMemoryDelete(array $arguments, Conversation $conversation): string
    {
        if ($this->memoryService === null) {
            return json_encode(['error' => 'Memory service not available']);
        }

        $scopeValue = $arguments['scope'] ?? '';
        $scope = MemoryScope::tryFrom($scopeValue);
        if (!$scope) {
            return json_encode(['error' => 'Invalid scope']);
        }

        $identifier = $arguments['identifier'] ?? '';
        if ($identifier === '') {
            return json_encode(['error' => 'identifier is required']);
        }

        $agent_id = $conversation->character ?? $conversation->id;

        $deleted = $this->memoryService->delete($scope, $agent_id, $identifier);

        return json_encode(['deleted' => $deleted]);
    }

    private function handleListApplications(): string
    {
        $packages = ClarionPackageServiceProvider::getPackageDescriptions();
        $apps = [];
        foreach ($packages as $name => $meta) {
            $apps[] = [
                'name' => $name,
                'description' => $meta['description'] ?? $name,
            ];
        }
        return json_encode($apps);
    }

    private function handleSearchOperations(array $arguments, Conversation $conversation): string
    {
        $query = $arguments['query'] ?? '';
        if (empty($query)) {
            return json_encode(['error' => 'query parameter is required']);
        }

        // Silently truncate long queries to a safe length
        $query = mb_substr($query, 0, 500);

        // 109-agent-as-capability (Phase 3/US1, data-model.md §5, Grounding
        // note 3): offerings matching the query must remain findable via
        // search_operations regardless of the real operation index's own
        // state -- appended into EVERY return path below, not only the
        // happy path.
        $offeringResults = $this->matchingCapabilityOfferingResults($query, $conversation);

        // 116-mcp-client-support (Foundational): cached external tools
        // matching the query must remain findable via search_operations
        // regardless of the real operation index's own state, exactly like
        // matchingCapabilityOfferingResults() just above -- appended into
        // EVERY return path below alongside $offeringResults, never only
        // the happy path.
        $externalToolResults = $this->matchingExternalToolResults($query, $conversation);

        // Graceful degradation: check table existence before search
        $searchService = app(OperationsSearchService::class);

        if (!$searchService->tableExists()) {
            return json_encode([
                'hint' => 'Search index is not available. Run reindex command first.',
                'results' => array_merge($offeringResults, $externalToolResults),
            ]);
        }

        // 128-project-command-indexing (Phase 3/US1): scope the search to
        // this conversation's own workspace so a matching project-defined
        // command surfaces alongside built-ins (data-model.md §2). When
        // $conversation->coding_project_id is null, search() behaves
        // exactly as before this feature (no project-command row is ever
        // eligible without a workspace scope).
        $results = $searchService->search($query, $conversation->coding_project_id);

        if (empty($results)) {
            // Check if the table exists but is empty vs no matches
            try {
                $count = \Illuminate\Support\Facades\DB::table('operation_search_index')->count();
                if ($count === 0) {
                    return json_encode([
                        'hint' => "Search index is empty. Run 'php artisan llm-client:reindex' first.",
                        'results' => array_merge($offeringResults, $externalToolResults),
                    ]);
                }
                // Table has data but query returned no matches
                return json_encode([
                    'hint' => 'No operations matched your query. Try broader search terms or use list_applications to browse available applications.',
                    'results' => array_merge($offeringResults, $externalToolResults),
                ]);
            } catch (\Throwable $e) {
                // Fallback if count fails
                return json_encode([
                    'hint' => 'Search index is not available. Run reindex command first.',
                    'results' => array_merge($offeringResults, $externalToolResults),
                ]);
            }
        }

        // Format results - decode paramSchema from JSON string to array using safe helper
        $formatted = [];
        foreach ($results as $row) {
            $type = $row->type ?? 'operation';

            if ($type === 'project_command') {
                // 128-project-command-indexing (Phase 3/US1, data-model.md
                // §2, research.md D5): a project-defined command row,
                // labeled distinctly from a built-in so its source is
                // always independently and correctly stated (FR-002,
                // FR-010), with its description/content resolvable without
                // any further lookup. operationId already carries 127's own
                // "{coding_project_id}:{name}" shape verbatim.
                $formatted[] = [
                    'type' => 'project_command',
                    'source' => 'Project command',
                    'operationId' => $row->operationId,
                    'summary' => $row->summary,
                    'content' => $row->promptContent,
                ];
            } elseif ($type === 'prompt') {
                $formatted[] = [
                    'type' => 'prompt',
                    'id' => $row->operationId,
                    'package' => $row->package_name,
                    'summary' => $row->summary,
                    'content' => $row->promptContent,
                    // 128-project-command-indexing (Phase 3/US1): additive
                    // source label so a project command sharing the same
                    // short name is never confused with a built-in
                    // (research.md D5) -- every existing key stays.
                    'source' => 'Built-in capability',
                ];
            } else {
                $formatted[] = [
                    'type' => 'operation',
                    'operationId' => $row->operationId,
                    'summary' => $row->summary,
                    'method' => $row->method,
                    'path' => $row->path,
                    'paramSchema' => OperationsSearchService::safeDecodeParamSchema($row->paramSchema),
                    // 128-project-command-indexing (Phase 3/US1): additive
                    // source label, same rationale as the 'prompt' branch
                    // above -- every existing key stays.
                    'source' => 'Built-in capability',
                ];
            }
        }

        $formatted = array_merge($formatted, $offeringResults, $externalToolResults);

        return json_encode(['results' => $formatted]);
    }

    /**
     * 109-agent-as-capability (Phase 3/US1, data-model.md §5, Grounding
     * note 3): a plain, non-indexed filter over CapabilityOffering rows
     * eligible to this conversation's own bound (caller) agent, matched
     * against capability_name/capability_description -- offering counts
     * per installation are small (research.md D2), so no full-text index
     * table is needed here, unlike operation_search_index's real-operation
     * case. Formatted via CapabilityCatalogMerger::formatOffering() (the
     * SAME recipe entriesFor() uses) plus the 'type' => 'operation'
     * wrapper every $formatted entry above already carries, so the two
     * call sites can never independently drift out of agreement about the
     * entry shape.
     *
     * @return array<int, array<string, mixed>>
     */
    private function matchingCapabilityOfferingResults(string $query, Conversation $conversation): array
    {
        if ($conversation->agent_id === null) {
            return [];
        }

        $needle = '%'.$query.'%';

        $offerings = \ClarionApp\LlmClient\Models\CapabilityOffering::where('caller_agent_id', $conversation->agent_id)
            ->where(function ($q) use ($needle) {
                $q->where('capability_name', 'like', $needle)
                    ->orWhere('capability_description', 'like', $needle);
            })
            ->get();

        return $offerings
            ->map(fn (\ClarionApp\LlmClient\Models\CapabilityOffering $offering) => array_merge(
                ['type' => 'operation'],
                CapabilityCatalogMerger::formatOffering($offering),
            ))
            ->values()
            ->all();
    }

    /**
     * 116-mcp-client-support (Foundational, research.md D4/D7): the sibling
     * of matchingCapabilityOfferingResults() immediately above for a
     * different non-OpenAPI source -- a plain, non-indexed filter over
     * cached McpClientTool rows belonging to a server this conversation's
     * own user is eligible for (McpClientServer::eligibleFor(), own rows
     * plus every installation-scoped row -- never another user's), matched
     * against the tool's own name/description. Read entirely from the
     * local cache a discovery refresh already populated -- this method
     * never talks to a configured server itself, the same "search never
     * calls a transport" guarantee matchingCapabilityOfferingResults()'s
     * own CapabilityOffering read already gets for free. Formatted via
     * McpClientToolCatalogMerger::formatTool() plus the identical
     * 'type' => 'operation' wrapper every other $formatted entry already
     * carries.
     *
     * A single server offering an unusually large matching catalog is
     * bounded to at most mcp_client.search_result_limit_per_server (default
     * 5) of its own matches, applied strictly after the eligibility/
     * currency/text-match filters above -- never before them, so the bound
     * only ever trims an excess of already-eligible, already-current,
     * already-matching rows. The bound is per server_id, independent of
     * every other server's own share (one server's excess never borrows
     * another's budget), and deterministic: the query is ordered by name
     * then id (both content-derived, never insertion order or a server's
     * own claimed relevance), so an identical search run again keeps the
     * identical subset.
     *
     * @return array<int, array<string, mixed>>
     */
    private function matchingExternalToolResults(string $query, Conversation $conversation): array
    {
        if ($conversation->user_id === null) {
            return [];
        }

        $needle = '%'.$query.'%';

        $tools = \ClarionApp\LlmClient\Models\McpClientTool::query()
            ->active()
            ->whereHas('server', function ($q) use ($conversation) {
                $q->eligibleFor((string) $conversation->user_id);
            })
            ->where(function ($q) use ($needle) {
                $q->where('name', 'like', $needle)
                    ->orWhere('description', 'like', $needle);
            })
            ->with('server')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $perServerLimit = (int) config('llm-client.mcp_client.search_result_limit_per_server', 5);

        return $tools
            ->filter(fn (\ClarionApp\LlmClient\Models\McpClientTool $tool) => $tool->server !== null)
            ->groupBy('server_id')
            ->flatMap(fn ($serverTools) => $serverTools->take($perServerLimit))
            ->map(fn (\ClarionApp\LlmClient\Models\McpClientTool $tool) => array_merge(
                ['type' => 'operation'],
                McpClientToolCatalogMerger::formatTool($tool, $tool->server),
            ))
            ->values()
            ->all();
    }

    private function handleExecuteOperation(array $arguments, Conversation $conversation, ?string $runId = null, bool $unattended = false): string
    {
        $operationId = $arguments['operationId'] ?? '';
        if (empty($operationId)) {
            return json_encode(['error' => 'operationId is required']);
        }

        $params = $arguments['parameters'] ?? [];

        // 112-coding-agent (Foundational, D2, data-model.md §4): every
        // coding-workspace operation's own `project` path argument is
        // cross-checked against $conversation->coding_project_id here,
        // BEFORE anything else in this method runs — independent of, and
        // checked before, isOperationPermitted()/isConfirmationRequired(),
        // so a misconfigured or overly broad tools.allow can never leak
        // cross-project access. Runs for every operation under the
        // coding-workspace prefix, so a newly added operation under that
        // prefix is covered automatically.
        if (str_starts_with($operationId, self::CODING_WORKSPACE_OPERATION_PREFIX)) {
            $rejection = $this->enforceCodingProjectBinding($conversation, $params);
            if ($rejection !== null) {
                return $rejection;
            }
        }

        // 109-agent-as-capability (Phase 3/US1, contracts/
        // capability-agent-call.md "Dispatch", research.md D1): a
        // synthetic capability-offering operationId is the offering's own
        // UUID primary key -- a single indexed lookup, checked BEFORE the
        // ApiManager/ApiCallValidator path below, since a synthetic id
        // would never resolve there. A hit routes to the nested
        // capability-agent call and returns immediately; a miss (the
        // overwhelmingly common case) falls through to today's exact code,
        // unchanged.
        $offering = \ClarionApp\LlmClient\Models\CapabilityOffering::find($operationId);
        if ($offering !== null) {
            $result = app(DelegationService::class)->invokeAsCapability($conversation, $offering, $params['input'] ?? '');

            return json_encode($result);
        }

        // 116-mcp-client-support (Foundational, research.md D5): an O(1)
        // indexed lookup on McpClientTool's own unique
        // synthetic_operation_id column, checked BEFORE the operation-
        // cache/ApiManager resolution below, at the same cost class already
        // accepted for CapabilityOffering just above. Deliberately NOT an
        // early return like the capability-offering check above it: an
        // external tool call must still pass through every remaining line
        // of this method exactly as a built-in operation already does --
        // the bound-agent-version narrowing, the delegation-chain
        // narrowing, and the unattended refuse-and-stop guarantee -- so
        // only the two lines resolving $method/$pathTemplate and the
        // validator call itself branch on whether this lookup hit; every
        // line after that is byte-for-byte the same, unconditional code
        // regardless of which branch ran.
        $externalTool = \ClarionApp\LlmClient\Models\McpClientTool::findBySyntheticId($operationId);
        $externalServer = $externalTool?->server;

        if ($externalTool !== null && str_starts_with($operationId, 'mcp:') && $externalServer === null) {
            // The cached tool row survived its server's own removal (a
            // soft-deleted McpClientServer, since the cascade-delete
            // foreign key only fires on a real row deletion) -- treated
            // identically to a syntactically-external id with no matching
            // row at all: a clean, local "no longer offered" result, never
            // a fall-through to ApiManager's own "unknown operation" error.
            $externalTool = null;
        }

        if ($externalTool !== null) {
            // A cached row can outlive the tool it once represented --
            // mcp_client_tools has no deleted_at column at all, so a
            // tool the server has since stopped offering is never
            // deleted by a refresh, only left behind by the next one
            // that didn't touch it (McpClientToolDiscoveryService's own
            // create/update-by-natural-key reconciliation). Delegates to
            // McpClientTool::scopeActive() -- the same currency check
            // matchingExternalToolResults() already applies for
            // search_operations -- rather than an independent comparison
            // of its own, so search and execute can never disagree about
            // whether this exact row currently counts as offered.
            if (!\ClarionApp\LlmClient\Models\McpClientTool::whereKey($externalTool->id)->active()->exists()) {
                $externalTool = null;
            }
        }

        if ($externalTool === null && str_starts_with($operationId, 'mcp:')) {
            return json_encode(['error' => 'This tool is no longer offered by its server. Search again for a current capability.']);
        }

        if ($externalTool !== null) {
            $method = 'MCP_EXTERNAL';
            $pathTemplate = "/mcp-client/{$externalServer->id}/{$externalTool->name}";
            $validation = app(McpClientCallValidator::class)->validate($operationId, $method, $pathTemplate);
        } else {
            // Check cache first — skip ApiManager lookup on hit
            $cached = $this->operationCache->get($conversation->id, $operationId);
            if ($cached) {
                $method = $cached['method'];
                $pathTemplate = $cached['path'];
            } else {
                $details = ApiManager::getOperationDetails($operationId);
                if (empty((array) $details)) {
                    return json_encode(['error' => "Unknown operation: {$operationId}"]);
                }

                // Cache the resolved operation details
                $this->operationCache->put($conversation->id, $operationId, $details);

                $method = strtoupper($details['method'] ?? 'GET');
                $pathTemplate = $details['path'] ?? '';
            }

            // Check confirmation/rejection
            $validation = ApiCallValidator::validate($operationId, $method, $pathTemplate);
        }

        // A bound agent version's own tools.deny/safety.* narrows what the
        // installation-wide check alone would have allowed — it never
        // widens past it (090-agent-version-binding, T028, contracts §3).
        // No-op when the conversation is unbound.
        $boundDefinition = $this->agentDefinitionResolver->effectiveDefinitionFor($conversation);
        if ($boundDefinition !== null && $validation['status'] !== ApiCallValidator::STATUS_REJECT) {
            if (!$boundDefinition->isOperationPermitted($operationId)) {
                $validation = [
                    'status' => ApiCallValidator::STATUS_REJECT,
                    'reason' => 'Operation not permitted by the agent version this conversation is bound to.',
                ];
            } elseif ($boundDefinition->isConfirmationRequired($operationId) && $validation['status'] !== ApiCallValidator::STATUS_CONFIRM) {
                $validation['status'] = ApiCallValidator::STATUS_CONFIRM;
            }
        }

        // A user who has deliberately relaxed confirmation for this
        // specific project gets it applied immediately instead of
        // pausing -- checked only for the two coding-workspace mutation
        // operations, only once both upstream sources of a CONFIRM status
        // above have already been combined, so relaxation overrides
        // either trigger uniformly. Reuses enforceCodingProjectBinding()'s
        // own lookup value ($params['path']['project']), not a new query
        // pattern. Never references PathContainment,
        // containmentFailureResponse(), or WorkspaceRefusalRecorder --
        // relaxation has no code path through which the boundary check or
        // refusal recording become visible to it.
        if (($operationId === self::CODING_WORKSPACE_WRITE_FILE_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_DELETE_FILE_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID)
            && $validation['status'] === ApiCallValidator::STATUS_CONFIRM) {
            $relaxedProjectId = $params['path']['project'] ?? null;
            $codingProject = $relaxedProjectId !== null
                ? \ClarionApp\LlmClient\Models\CodingProject::find($relaxedProjectId)
                : null;

            if ($codingProject !== null && $codingProject->confirmation_relaxed) {
                $validation['status'] = ApiCallValidator::STATUS_ALLOW;
            }
        }

        // 123-sandboxed-shell-execution, US2 (FR-004/FR-006, contracts/
        // command-allowlist.md §2): a second, independent path to
        // STATUS_ALLOW for runCommand only -- a command matching the
        // workspace's own command_allowlist runs without prompting even
        // when confirmation_relaxed was never set. Checked in the same
        // seam, immediately after the relaxation check above, so either
        // mechanism alone is sufficient; this never requires both (an
        // allowlist match on a project with confirmation_relaxed still
        // false, or vice versa, each independently reach STATUS_ALLOW).
        // Reuses the same $params['path']['project'] lookup pattern as
        // the relaxation check above -- no new query shape. Never
        // consulted by PathContainment/WorkspaceRefusalRecorder,
        // mirroring confirmation_relaxed's own identical guarantee: an
        // allowlisted command still passes through the unmodified
        // containment check exactly as before.
        if ($operationId === self::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID
            && $validation['status'] === ApiCallValidator::STATUS_CONFIRM) {
            $allowlistProjectId = $params['path']['project'] ?? null;
            $allowlistProject = $allowlistProjectId !== null
                ? \ClarionApp\LlmClient\Models\CodingProject::find($allowlistProjectId)
                : null;

            $requestedCommand = $params['body']['command'] ?? null;

            if ($allowlistProject !== null
                && is_string($requestedCommand)
                && (new CommandAllowlistMatcher())->matches($allowlistProject->command_allowlist, $requestedCommand)) {
                $validation['status'] = ApiCallValidator::STATUS_ALLOW;
            }
        }

        // A helper's own attempt is also bound by the CURRENT permissions
        // of every ancestor in the specific delegation chain that routed
        // the work to it — checked live, on every attempt, not only at
        // assignment time (100-subagent-tool-restrictions, FR-004/FR-005/
        // FR-006). Never overwrites an installation-denylist rejection
        // already found upstream; a chain-derived rejection does override
        // a prior `confirm` status (reject wins).
        if ($validation['status'] !== ApiCallValidator::STATUS_REJECT) {
            $chain = $this->effectiveBoundResolver->check($conversation, $operationId);
            if (!$chain['allowed']) {
                $validation = [
                    'status' => ApiCallValidator::STATUS_REJECT,
                    'reason' => "Operation not permitted: ancestor agent \"{$chain['blocking_agent_name']}\" ({$chain['levels_up']} level(s) up in this delegation chain) does not permit \"{$operationId}\".",
                ];
            }
        }

        // Unattended refuse-and-stop guarantee (scheduler-triggered runs):
        // inserted after the delegation-chain check above, which can itself
        // upgrade $validation['status'] to STATUS_REJECT ("reject wins",
        // overriding a prior confirm) -- checking any earlier would let an
        // unattended run miss a chain-derived rejection and hand it back to
        // the model as ordinary tool-result data below. A rejection always
        // stops the run outright rather than being fed back for the model
        // to try something else; a confirmation-required operation either
        // was pre-authorized in advance (checked once, against the bound
        // agent's own declared list, never via a live prompt) or the run
        // stops here too -- it is never auto-approved and never left
        // pending for nobody to answer.
        if ($unattended) {
            if ($validation['status'] === ApiCallValidator::STATUS_REJECT) {
                throw new UnattendedActionRefusedException(
                    $operationId,
                    "Action outside the permitted set: {$operationId}.",
                );
            }

            if ($validation['status'] === ApiCallValidator::STATUS_CONFIRM) {
                if ($boundDefinition !== null && $boundDefinition->isUnattendedAuthorized($operationId)) {
                    // Proceed exactly as if already confirmed -- falls
                    // through to executeApiCall() below without ever
                    // constructing the __requires_confirmation marker.
                    $validation['status'] = ApiCallValidator::STATUS_ALLOW;
                } else {
                    throw new UnattendedActionRefusedException(
                        $operationId,
                        "Action requires confirmation and was not pre-authorized for unattended execution: {$operationId}.",
                    );
                }
            }
        }

        if ($validation['status'] === 'reject') {
            return json_encode(['error' => $validation['reason'] ?? 'Operation rejected']);
        }

        if ($validation['status'] === 'confirm') {
            // For the two coding-workspace mutations only, surface the
            // run's aggregate scope BEFORE the ordinary per-file marker
            // below, when admitting this file would newly cross
            // scope_surface_threshold_files and this run has not already
            // had an approved scope_surface confirmation. Additive, never
            // a replacement — a run whose actual scope never crosses the
            // threshold falls straight through to the ordinary marker
            // exactly as before.
            $scopeSurfaceMarker = $this->codingWorkspaceScopeSurfaceMarker($operationId, $method, $pathTemplate, $params, $runId, $conversation);
            if ($scopeSurfaceMarker !== null) {
                return $scopeSurfaceMarker;
            }

            // 126-git-operations-confirmation, US2 (Grounding note 10): the
            // one shared seam every one of the four new mutating git
            // operations eventually confirms through -- null for every
            // other operationId (falls through unchanged, identical
            // contract to codingWorkspaceScopeSurfaceMarker()'s own
            // null-fallthrough immediately above), a pre-confirmation
            // refusal JSON for a git operation that fails one of its own
            // preconditions (never reaches a confirmation marker at all),
            // or a fully-built confirmation marker whose confirmation_type
            // is git_branch/git_commit/git_rewrite_history/git_publish
            // (data-model.md §2) -- never 'coding_workspace_command', so
            // the ternary immediately below is never reached for a git
            // operation.
            $gitConfirmationMarker = $this->gitOperationConfirmationPreview($operationId, $method, $pathTemplate, $params);
            if ($gitConfirmationMarker !== null) {
                return $gitConfirmationMarker;
            }

            // 116-mcp-client-support (Foundational, research.md D6):
            // server_name is the server's own CONFIGURED name (set by
            // whoever added the server, at store() time) -- never the
            // tool's own untrusted name/description -- so the confirmation
            // prompt can name which external server will carry this out
            // without ever surfacing server-supplied text as the thing
            // that names it.
            if ($externalTool !== null) {
                return json_encode([
                    '__requires_confirmation' => true,
                    'confirmation_type' => 'external_tool',
                    'operationId' => $operationId,
                    'method' => $method,
                    'path' => $pathTemplate,
                    'server_name' => $externalServer->name,
                    'tool_name' => $externalTool->name,
                    'parameters' => $params,
                ]);
            }

            // Return a special marker — the stream handler will detect this and suspend.
            // 123-sandboxed-shell-execution, US2 (contracts/run-command.md
            // §1): runCommand carries its own confirmation_type, distinct
            // from the generic 'api_call' every other confirm-required
            // operation still uses, so the confirming UI can show the
            // command-specific prompt. The actual command text itself is
            // already carried verbatim in 'parameters' (params['body']
            // ['command']) exactly like every other operation's arguments
            // -- no separate top-level field is needed for FR-003's "show
            // the actual command" guarantee.
            return json_encode([
                '__requires_confirmation' => true,
                'confirmation_type' => ($operationId === self::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID
                        || $operationId === self::CODING_WORKSPACE_RUN_CODE_OPERATION_ID)
                    ? 'coding_workspace_command'
                    : 'api_call',
                'operationId' => $operationId,
                'method' => $method,
                'path' => $pathTemplate,
                'parameters' => $params,
            ]);
        }

        // Execute directly
        return $this->executeApiCall($operationId, $method, $pathTemplate, $params, $conversation);
    }

    /**
     * The scope-surfacing check layered in front of the ordinary per-file
     * writeFile/deleteFile confirmation marker. Returns the
     * scope_surface-typed marker JSON when admitting this call's own
     * target file would newly cross
     * config('llm-client.coding_agent.scope_surface_threshold_files') and
     * this run has not already had an approved scope_surface
     * confirmation (RunTraceQuery::scopeSurfaceStateForRun()); returns
     * null otherwise, so the caller falls through to the ordinary
     * api_call marker unchanged (both for every non-mutation operation
     * and for a run whose actual scope never crosses the threshold).
     *
     * A null $runId (no run trace recorder configured, or a call outside
     * a tracked run) is treated the same as "nothing touched yet" would
     * be pointless to query — scope-surfacing is simply skipped, exactly
     * as every other run-trace-derived feature in this class degrades
     * when $this->runTraceRecorder/$runId is unavailable.
     */
    private function codingWorkspaceScopeSurfaceMarker(string $operationId, string $method, string $pathTemplate, array $params, ?string $runId, Conversation $conversation): ?string
    {
        if ($runId === null) {
            return null;
        }

        if ($operationId !== self::CODING_WORKSPACE_WRITE_FILE_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_DELETE_FILE_OPERATION_ID) {
            return null;
        }

        $filePath = $params['body']['path'] ?? $params['query']['path'] ?? null;
        if (!is_string($filePath) || $filePath === '') {
            return null;
        }

        $state = $this->runTraceQuery->scopeSurfaceStateForRun((string) $conversation->user_id, $runId);
        if ($state['already_surfaced']) {
            return null;
        }

        $threshold = (int) config('llm-client.coding_agent.scope_surface_threshold_files', 8);
        $touchedCount = count($state['touched_paths']);
        if (($touchedCount + 1) <= $threshold) {
            return null;
        }

        return json_encode([
            '__requires_confirmation' => true,
            'confirmation_type' => 'scope_surface',
            'operationId' => $operationId,
            'method' => $method,
            'path' => $pathTemplate,
            'parameters' => $params,
            'files_touched_so_far' => $state['touched_paths'],
            'would_add' => $filePath,
            'threshold' => $threshold,
        ]);
    }

    /**
     * 126-git-operations-confirmation, US2 (Grounding note 10, data-model.md
     * §2). The one shared confirmation-building seam every one of the four
     * new mutating git operations eventually participates in -- extended
     * one operationId at a time by each later story, never one parallel
     * method per operation.
     *
     * Returns null immediately for any operationId other than the four new
     * ones (identical null-fallthrough contract to
     * codingWorkspaceScopeSurfaceMarker() above -- the caller falls
     * through to the ordinary generic marker unchanged). As of this story
     * only gitCommit is wired; gitBranch/gitRewriteHistory/gitPush all
     * still fall through as null until their own stories add a branch
     * here.
     *
     * `CodingProject` is loaded unscoped by user_id (Grounding note 12 --
     * safe here for the identical reason it is already safe at the
     * confirmation_relaxed check above: enforceCodingProjectBinding() has
     * already verified, earlier in this same call, that
     * $conversation->coding_project_id equals the requested project id,
     * and the conversation itself is already scoped to the authenticated
     * actor upstream).
     *
     * For gitCommit: GitOperationInspector::previewCommit() is the single
     * source of truth for every one of its own preconditions (not a
     * repository, a path outside the working tree, nothing to commit) --
     * any refusal there is returned as a plain, unaudited {error, code}
     * JSON string, never as a confirmation marker (research.md D4/D5/D6:
     * no confirmation is ever constructed for a call that cannot
     * possibly succeed). A successful preview builds the git_commit-typed
     * marker (data-model.md §2), with `parameters.body.paths` PINNED to
     * the resolved file list -- never the caller's own original,
     * possibly-omitted `paths` request -- so approving this exact prompt
     * later stages and commits exactly the files shown here, even if
     * further changes are made to the workspace while the confirmation is
     * pending (research.md D6).
     */
    private function gitOperationConfirmationPreview(string $operationId, string $method, string $pathTemplate, array $params): ?string
    {
        if ($operationId !== self::CODING_WORKSPACE_GIT_COMMIT_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_GIT_PUSH_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID) {
            return null;
        }

        $projectId = $params['path']['project'] ?? null;
        $project = $projectId !== null
            ? \ClarionApp\LlmClient\Models\CodingProject::find($projectId)
            : null;

        if ($project === null) {
            // No resolvable project at this point -- falls through to the
            // ordinary generic marker below rather than fabricating a
            // refusal for a state enforceCodingProjectBinding() should
            // already have caught upstream.
            return null;
        }

        if ($operationId === self::CODING_WORKSPACE_GIT_PUSH_OPERATION_ID) {
            return $this->gitPushConfirmationPreview($project, $method, $pathTemplate, $params);
        }

        if ($operationId === self::CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID) {
            return $this->gitBranchConfirmationPreview($project, $method, $pathTemplate, $params);
        }

        if ($operationId === self::CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID) {
            return $this->gitRewriteHistoryConfirmationPreview($project, $method, $pathTemplate, $params);
        }

        $requestedPaths = $params['body']['paths'] ?? null;
        $preview = $this->gitOperationInspector->previewCommit(
            $project->root_path,
            is_array($requestedPaths) ? $requestedPaths : null,
        );

        if (!($preview['ok'] ?? false)) {
            return json_encode([
                'error' => $preview['reason'] ?? 'Commit refused.',
                'code' => $preview['code'] ?? 'git_command_failed',
            ]);
        }

        $pinnedParams = $params;
        $pinnedParams['body']['paths'] = $preview['files'];

        return json_encode([
            '__requires_confirmation' => true,
            'confirmation_type' => 'git_commit',
            'operationId' => $operationId,
            'method' => $method,
            'path' => $pathTemplate,
            'parameters' => $pinnedParams,
            'files' => $preview['files'],
            'diff_stat' => $preview['diff_stat'],
        ]);
    }

    /**
     * 126-git-operations-confirmation, US3 (research.md D5/D6, contracts/
     * git-publish.md §1): the gitPush arm of gitOperationConfirmationPreview()
     * above, split out to keep that method's shared project-resolution
     * guard in one place. `git_publish_disabled`/`git_no_remote_configured`
     * (and any other GitOperationInspector::previewPush() refusal) are
     * returned as a plain, unaudited {error, code} JSON string, never as a
     * confirmation marker -- no confirmation is ever constructed for a
     * publish that cannot possibly succeed (D5). A successful preview
     * builds the git_publish-typed marker (data-model.md §2), with
     * `parameters.body.pinned_head` PINNED to the resolved local HEAD --
     * approving this exact prompt later pushes exactly that commit, even
     * if further local commits are made while the confirmation is pending
     * (D6).
     */
    private function gitPushConfirmationPreview(\ClarionApp\LlmClient\Models\CodingProject $project, string $method, string $pathTemplate, array $params): string
    {
        $requestedRemote = $params['body']['remote'] ?? null;
        $requestedBranch = $params['body']['branch'] ?? null;

        $preview = $this->gitOperationInspector->previewPush(
            $project,
            is_string($requestedRemote) ? $requestedRemote : null,
            is_string($requestedBranch) ? $requestedBranch : null,
        );

        if (!($preview['ok'] ?? false)) {
            return json_encode([
                'error' => $preview['reason'] ?? 'Publishing refused.',
                'code' => $preview['code'] ?? 'git_publish_disabled',
            ]);
        }

        $pinnedParams = $params;
        $pinnedParams['body']['remote'] = $preview['remote'];
        $pinnedParams['body']['branch'] = $preview['branch'];
        $pinnedParams['body']['pinned_head'] = $preview['pinned_head'];

        return json_encode([
            '__requires_confirmation' => true,
            'confirmation_type' => 'git_publish',
            'operationId' => self::CODING_WORKSPACE_GIT_PUSH_OPERATION_ID,
            'method' => $method,
            'path' => $pathTemplate,
            'parameters' => $pinnedParams,
            'remote' => $preview['remote'],
            'branch' => $preview['branch'],
            'pinned_head' => $preview['pinned_head'],
            'remote_url_sanitized' => $preview['remote_url_sanitized'],
            'commits_ahead' => $preview['commits_ahead'],
            'creates_remote_branch' => $preview['creates_remote_branch'],
        ]);
    }

    /**
     * 126-git-operations-confirmation, US4 (research.md D6, contracts/
     * git-branch.md §1): the gitBranch arm of
     * gitOperationConfirmationPreview() above, split out the same way
     * gitPushConfirmationPreview() is. `git_not_a_repository` ->
     * `git_invalid_reference` -> `git_branch_already_exists` (and any
     * other GitOperationInspector::previewCreateBranch() refusal) are
     * returned as a plain, unaudited {error, code} JSON string, never as a
     * confirmation marker -- no confirmation is ever constructed for a
     * branch creation that cannot possibly succeed (D4/D5/D6). A
     * successful preview builds the git_branch-typed marker (data-model.md
     * §2), with `parameters.body.start_point` PINNED to the resolved
     * hash -- approving this exact prompt later creates the branch from
     * exactly that commit, even if the repository's HEAD moves while the
     * confirmation is pending (D6).
     */
    private function gitBranchConfirmationPreview(\ClarionApp\LlmClient\Models\CodingProject $project, string $method, string $pathTemplate, array $params): string
    {
        $requestedName = $params['body']['name'] ?? null;
        $requestedStartPoint = $params['body']['start_point'] ?? null;

        if (!is_string($requestedName) || $requestedName === '') {
            return json_encode([
                'error' => 'A branch name is required.',
                'code' => 'git_invalid_reference',
            ]);
        }

        $preview = $this->gitOperationInspector->previewCreateBranch(
            $project->root_path,
            $requestedName,
            is_string($requestedStartPoint) ? $requestedStartPoint : null,
        );

        if (!($preview['ok'] ?? false)) {
            return json_encode([
                'error' => $preview['reason'] ?? 'Could not create branch.',
                'code' => $preview['code'] ?? 'git_invalid_reference',
            ]);
        }

        $pinnedParams = $params;
        $pinnedParams['body']['name'] = $preview['branch_name'];
        $pinnedParams['body']['start_point'] = $preview['start_point_resolved']['hash'];

        return json_encode([
            '__requires_confirmation' => true,
            'confirmation_type' => 'git_branch',
            'operationId' => self::CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID,
            'method' => $method,
            'path' => $pathTemplate,
            'parameters' => $pinnedParams,
            'branch_name' => $preview['branch_name'],
            'start_point_resolved' => $preview['start_point_resolved'],
        ]);
    }

    /**
     * 126-git-operations-confirmation, US5 (research.md D6/D7, contracts/
     * git-rewrite-history.md §1): the gitRewriteHistory arm of
     * gitOperationConfirmationPreview() above, split out the same way
     * gitPushConfirmationPreview()/gitBranchConfirmationPreview() are.
     * `mode` is checked against the three recognized `git reset` modes
     * before `GitOperationInspector::previewRewriteHistory()` is ever
     * called -- a request naming anything else is refused as a plain,
     * unaudited {error, code} JSON string, malformed and never audited,
     * mirroring 125's own unrecognized-language precedent (research.md
     * D4/D5). `git_not_a_repository`/`git_invalid_reference` (and any
     * other GitOperationInspector::previewRewriteHistory() refusal) are
     * returned the same way -- no confirmation is ever constructed for a
     * reset that cannot possibly succeed. A successful preview builds the
     * git_rewrite_history-typed marker (data-model.md §2), with
     * `parameters.body.target` PINNED to the resolved hash -- approving
     * this exact prompt later resets to exactly that commit, even if the
     * repository's HEAD moves while the confirmation is pending (D6).
     */
    private function gitRewriteHistoryConfirmationPreview(\ClarionApp\LlmClient\Models\CodingProject $project, string $method, string $pathTemplate, array $params): string
    {
        $requestedMode = $params['body']['mode'] ?? null;
        $requestedTarget = $params['body']['target'] ?? null;

        if (!is_string($requestedMode) || !in_array($requestedMode, ['reset_soft', 'reset_mixed', 'reset_hard'], true)) {
            return json_encode([
                'error' => 'mode must be one of reset_soft, reset_mixed, reset_hard.',
                'code' => 'git_invalid_mode',
            ]);
        }

        if (!is_string($requestedTarget) || $requestedTarget === '') {
            return json_encode([
                'error' => 'A target reference is required.',
                'code' => 'git_invalid_reference',
            ]);
        }

        $preview = $this->gitOperationInspector->previewRewriteHistory(
            $project->root_path,
            $requestedMode,
            $requestedTarget,
        );

        if (!($preview['ok'] ?? false)) {
            return json_encode([
                'error' => $preview['reason'] ?? 'Could not reset this branch.',
                'code' => $preview['code'] ?? 'git_invalid_reference',
            ]);
        }

        $pinnedParams = $params;
        $pinnedParams['body']['mode'] = $requestedMode;
        $pinnedParams['body']['target'] = $preview['target_resolved'];

        return json_encode([
            '__requires_confirmation' => true,
            'confirmation_type' => 'git_rewrite_history',
            'operationId' => self::CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID,
            'method' => $method,
            'path' => $pathTemplate,
            'parameters' => $pinnedParams,
            'commits_removed_from_branch' => $preview['commits_removed_from_branch'],
            'uncommitted_changes_would_be_discarded' => $preview['uncommitted_changes_would_be_discarded'],
            'discarded_paths' => $preview['discarded_paths'],
        ]);
    }

    /**
     * The coding-workspace project-binding guard (112-coding-agent,
     * Foundational, D2, data-model.md §4). `$params` is the raw
     * `execute_operation` tool-call `parameters` argument (the
     * {path, query, body} shape McpToolExecutor::extractArguments() also
     * reads) — the requested project id is read directly from
     * `$params['path']['project']`, never from the resolved HTTP path,
     * since this check must run before the path template is even
     * substituted.
     *
     * Returns a hard-reject JSON string (the same shape an unpermitted
     * operation returns) when the conversation has no bound project or
     * the requested project does not match it; returns null when the
     * call may proceed to the ordinary isOperationPermitted()/
     * isConfirmationRequired() checks.
     */
    private function enforceCodingProjectBinding(Conversation $conversation, array $params): ?string
    {
        $requestedProject = $params['path']['project'] ?? null;

        if ($conversation->coding_project_id === null
            || (string) $conversation->coding_project_id !== (string) $requestedProject) {
            return json_encode(['error' => 'Operation rejected: this conversation is not bound to the requested project.']);
        }

        return null;
    }

    /**
     * 112-coding-agent (US1, data-model.md §6): the action content a
     * confirmed writeFile/deleteFile call is closed with once approved and
     * executed, so RunTraceQuery's run-trace change-report fallback
     * (RunTraceQuery::changedFilesFromRunTrace()) can read the operationId
     * and target path back out of the run trace for a non-git-backed
     * project — mirroring the existing PAGE_TEXT_OPERATION_ID
     * envelope-content precedent (executeApiCall()), but scoped to
     * exactly these two operationIds so every other confirmed operation's
     * action content is completely unaffected.
     *
     * $arguments is the confirmed call's own {path, query, body}
     * parameters (the same shape enforceCodingProjectBinding() reads
     * `path.project` from) — writeFile carries its target file path under
     * `body.path` (contracts §2 body {path, content}), deleteFile under
     * `query.path` (contracts §2 query path).
     *
     * Returns null for any other operationId, and is only ever called
     * from the approved branch of resume()/resumeSync() — a declined
     * confirmation never reaches this, and never executeApiCall(), so it
     * is never recorded as an executed change (data-model.md §6).
     */
    private function codingWorkspaceChangeActionContent(string $operationId, array $arguments): ?string
    {
        if ($operationId !== self::CODING_WORKSPACE_WRITE_FILE_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_DELETE_FILE_OPERATION_ID) {
            return null;
        }

        $path = $arguments['body']['path'] ?? $arguments['query']['path'] ?? null;
        if (!is_string($path) || $path === '') {
            return null;
        }

        return json_encode(['operationId' => $operationId, 'path' => $path]);
    }

    /**
     * 123-sandboxed-shell-execution, US2, T029 (data-model.md §3a's
     * `refused` status). Called from the declined-confirmation branch of
     * both resume() and resumeSync(), scoped narrowly to runCommand --
     * every other declined operationId (writeFile/deleteFile/scope_surface/
     * declarative_memory/external_tool) is a silent no-op here, exactly
     * as before this feature. This table's ONLY source for a `refused`
     * row: the separate, pre-existing coding_workspace_refusals table
     * (the workspace-root-unreachable case recorded by
     * CodingWorkspaceController::runCommand() itself, Phase 3/T016) is a
     * different table for a different, unrelated case and is never
     * touched here.
     *
     * $pending is the pause marker's own stored shape ({operationId,
     * arguments, ...}) -- 'arguments' carries the confirmed call's
     * {path, query, body} parameters, the same shape
     * codingWorkspaceChangeActionContent() reads from, one level up
     * (executeApiCall()'s own $params argument).
     *
     * 126-git-operations-confirmation, US2 (Grounding note 10) widens this
     * to also recognize a declined gitCommit -- unlike runCommand, a git
     * operation's request body has no literal `command` string, so its
     * own branch reconstructs a human-readable one from the pinned
     * `message`/`paths` (identical text to
     * CodingWorkspaceController::buildCommitCommandString(), and to
     * contracts/git-commit.md's own Declined-section example) rather than
     * reading one verbatim. US3 widens it again for a declined gitPush --
     * reconstructed from the pinned `remote`/`pinned_head`/`branch`
     * (identical text to CodingWorkspaceController::buildPushCommandString(),
     * and to contracts/git-publish.md's own Declined-section example),
     * D8-sanitizing the reconstructed `remote` value in case a caller
     * passed a literal, credential-bearing URL instead of a configured
     * remote name.
     */
    private function recordDeclinedCommandExecution(array $pending, Conversation $conversation): void
    {
        $operationId = $pending['operationId'] ?? null;

        if ($operationId !== self::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_GIT_COMMIT_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_GIT_PUSH_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID
            && $operationId !== self::CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID) {
            return;
        }

        $arguments = $pending['arguments'] ?? [];
        $projectId = $arguments['path']['project'] ?? null;

        if ($projectId === null) {
            return;
        }

        if ($operationId === self::CODING_WORKSPACE_GIT_COMMIT_OPERATION_ID) {
            $message = $arguments['body']['message'] ?? null;
            $paths = $arguments['body']['paths'] ?? null;

            if (!is_string($message) || !is_array($paths)) {
                return;
            }

            $command = 'git commit -m "'.addslashes($message).'" -- '.implode(' ', $paths);
        } elseif ($operationId === self::CODING_WORKSPACE_GIT_PUSH_OPERATION_ID) {
            $remote = $arguments['body']['remote'] ?? null;
            $pinnedHead = $arguments['body']['pinned_head'] ?? null;
            $branch = $arguments['body']['branch'] ?? null;

            if (!is_string($remote) || !is_string($pinnedHead) || !is_string($branch)) {
                return;
            }

            $sanitizedRemote = $this->gitOperationInspector->sanitizeRemoteUrl($remote);
            $command = "git push {$sanitizedRemote} {$pinnedHead}:refs/heads/{$branch}";
        } elseif ($operationId === self::CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID) {
            $name = $arguments['body']['name'] ?? null;
            $resolvedStartPoint = $arguments['body']['start_point'] ?? null;

            if (!is_string($name) || !is_string($resolvedStartPoint)) {
                return;
            }

            $command = "git branch {$name} {$resolvedStartPoint}";
        } elseif ($operationId === self::CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID) {
            $mode = $arguments['body']['mode'] ?? null;
            $target = $arguments['body']['target'] ?? null;

            if (!is_string($mode) || !is_string($target)) {
                return;
            }

            $flag = str_replace('reset_', '--', $mode);
            $command = "git reset {$flag} {$target}";
        } else {
            $command = $arguments['body']['command'] ?? null;

            if (!is_string($command)) {
                return;
            }
        }

        $agentName = $conversation->agent_id !== null
            ? Agent::where('id', $conversation->agent_id)->value('name')
            : null;

        // network_enabled is hardcoded false here, mirroring
        // CodingWorkspaceController::runCommand()'s own identical
        // placeholder (Phase 3/T016) -- Phase 6/T047 replaces both with
        // a real CodingProject.network_enabled column read.
        \ClarionApp\LlmClient\Models\CodingCommandExecution::create([
            'coding_project_id' => $projectId,
            'user_id' => $conversation->user_id,
            'command' => $command,
            'status' => 'refused',
            'exit_code' => null,
            'timed_out' => false,
            'stdout' => null,
            'stderr' => null,
            'output_truncated' => false,
            'network_enabled' => false,
            'duration_ms' => null,
            'agent_id' => $conversation->agent_id,
            'agent_name' => $agentName,
            'conversation_id' => $conversation->id,
        ]);
    }

    /**
     * Wrap a page/text fetch result in a source envelope (feature 111, US1/US5).
     *
     * The envelope (data-model.md §3) carries the fetch input URL (source.url —
     * the url argument of the page/text call, never rewritten), the optional
     * page title (source.title — parsed from the page, never fabricated), the
     * body text wrapped in the untrusted-response delimiters (content), and a
     * reference_id set by ToolResultCondenser when the content is condensed.
     *
     * Static and pure so it can be exercised without constructing the (heavy)
     * AgentLoopService; the condenser is injected so callers can pass their
     * configured instance.
     *
     * @return array{source: array{url: string, title: string|null}, content: string, reference_id: string|null}
     */
    public static function buildPageTextEnvelope(string $url, ?string $title, string $body, string $conversationId, ?ToolResultCondenser $condenser = null): array
    {
        $blockBuilder = new RubricJudgmentPromptBuilder();
        $wrapped = $blockBuilder->untrustedResponseBlock($body, []);

        $condenser = $condenser ?? new ToolResultCondenser();
        $condensed = $condenser->condense($conversationId, 'execute_operation', $wrapped);

        return [
            'source' => ['url' => $url, 'title' => $title],
            'content' => $condensed['content'],
            'reference_id' => $condensed['reference_id'] ?? null,
        ];
    }

    /**
     * 123-sandboxed-shell-execution, US1 (research.md D9, contracts/
     * run-command.md §2). Replaces a runCommand result's `stdout`/`stderr`
     * with a single combined, untrusted-content-wrapped `output` field
     * (CommandOutputPromptBuilder -- new, command-appropriate wording, not
     * a reuse of untrustedResponseBlock()'s eval-scoring-specific text).
     * Every other key (status, command, exit_code, timed_out,
     * output_truncated, network_enabled, duration_ms, reason) is passed
     * through completely unchanged -- structured metadata is never
     * wrapped, only the free-text output.
     *
     * Static and pure, mirroring buildPageTextEnvelope()'s own shape, so
     * it can be exercised directly without constructing the (heavy)
     * AgentLoopService.
     *
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    public static function buildCommandOutputEnvelope(array $decoded): array
    {
        $stdout = (string) ($decoded['stdout'] ?? '');
        $stderr = (string) ($decoded['stderr'] ?? '');
        $combined = "stdout:\n{$stdout}\n\nstderr:\n{$stderr}";

        $blockBuilder = new CommandOutputPromptBuilder();
        $wrapped = $blockBuilder->untrustedCommandOutputBlock($combined);

        $envelope = $decoded;
        unset($envelope['stdout'], $envelope['stderr']);
        $envelope['output'] = $wrapped;

        return $envelope;
    }

    public function executeApiCall(string $operationId, string $method, string $pathTemplate, array $params, Conversation $conversation): string
    {
        // research.md D3: the branch that matters most — execute_operation
        // is the path every ordinary chat turn, and therefore every
        // eval-run case, actually uses. Checked before any session/token
        // resolution is attempted, so a null-user eval-run conversation
        // never falls through to executeHttpCall()'s own token-minting
        // guard.
        if (Context::get('eval_run_simulating_tools', false)) {
            $schema = $this->toolRegistry->inputSchemaForOperationId($operationId);
            $result = $this->toolExecutor->simulateCall(['inputSchema' => $schema ?? []]);
            $this->lastOperationDispatchOutcome = $result;

            return $this->extractResultContent($result);
        }

        $session = $this->getOrCreateSession($conversation);
        $resolved = $this->toolExecutor->extractArguments($params, $pathTemplate);

        // 122-workspace-browser-ui, US3 (research.md D5): threads the
        // triggering conversation's identity across this genuine outgoing
        // HTTP hop, narrowly, only for the coding-workspace mutation/
        // command operations whose controller methods need it to
        // attribute a change/execution record -- every other operation
        // id's outgoing call shape is completely unchanged. The receiving
        // controller independently re-verifies this header against
        // Auth::id()-owned data before trusting it for anything; a caller
        // who forged this header on a direct (non-agent) request gains
        // nothing, since only this exact internal call site ever attaches
        // it. 123-sandboxed-shell-execution, US1 extends this condition to
        // the runCommand operationId, so CodingWorkspaceController::
        // resolveAttribution() actually receives the header for a command
        // execution's own audit row. 126-git-operations-confirmation, US2
        // (Grounding note 10) extends it again to gitCommit, for the
        // identical reason -- its own resolveAttribution() call needs
        // this header too. US3 extends it once more to gitPush, and US4
        // once more to gitBranch, for the same reason.
        $extraHeaders = [];
        if ($operationId === self::CODING_WORKSPACE_WRITE_FILE_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_DELETE_FILE_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_RUN_CODE_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_GIT_COMMIT_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_GIT_PUSH_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_GIT_BRANCH_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_GIT_REWRITE_HISTORY_OPERATION_ID) {
            $extraHeaders['X-Llm-Client-Conversation-Id'] = (string) $conversation->id;
        }

        // 123-sandboxed-shell-execution, US1 (research.md D2): the
        // runCommand operationId's own internal HTTP call carries an
        // explicit timeout sized from its own configured wall-clock
        // limit -- closing the exact gap runTests()'s own call site still
        // has (Grounding note 2's decision, held unchanged: runTests()
        // itself is not touched by this feature). Every other operation
        // id leaves this null, so McpToolExecutor::executeHttpCall()
        // applies no explicit timeout for them, unchanged.
        $commandTimeoutSeconds = null;
        if ($operationId === self::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_RUN_CODE_OPERATION_ID) {
            $commandTimeoutSeconds = (int) config('llm-client.coding_agent.command_timeout_seconds', 60);
        }

        // Every other operation id's call keeps the exact 5-argument shape
        // it always had -- $extraHeaders/$commandTimeoutSeconds are only
        // ever actually non-default for the coding-workspace mutation/
        // command operations above, so no other call site's observable
        // behavior is different from before this feature.
        $result = (empty($extraHeaders) && $commandTimeoutSeconds === null)
            ? $this->toolExecutor->executeHttpCall($method, $resolved['path'], $resolved['query'], $resolved['body'], $session)
            : $this->toolExecutor->executeHttpCall($method, $resolved['path'], $resolved['query'], $resolved['body'], $session, $extraHeaders, $commandTimeoutSeconds);
        $this->lastOperationDispatchOutcome = $result;
        $raw = $this->extractResultContent($result);

        // Foundational (security-critical, D5, FR-010/FR-011/FR-012): every
        // execute_operation GET result, for every agent bound to the
        // conversation, is run through OwnerScopedResultFilter before
        // anything else -- including feature 111's own envelope-wrapping
        // branch immediately below -- ever sees it, so a foreign-owned row
        // can never survive by being wrapped inside an envelope the filter
        // never inspected. $conversation->user_id is the same identity
        // getOrCreateSession() already resolved above to mint this call's
        // bearer token -- no new identity lookup. Never throws: a body
        // that does not decode to an array is unchanged (json_decode()
        // returns null for it and $raw !== 'null', so the block below is
        // skipped entirely).
        $decoded = json_decode($raw, true);
        if ($decoded !== null || $raw === 'null') {
            $filtered = $this->ownerScopedResultFilter->apply($decoded, (string) $conversation->user_id);
            $raw = json_encode($filtered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        // Feature 111 (US1/US5): wrap page/text results in a source envelope so
        // the consulted-source manifest can be derived and the body is treated
        // as untrusted data. Other operations pass through unchanged.
        if ($operationId === self::PAGE_TEXT_OPERATION_ID) {
            // buildExecuteOperationSchema() declares `parameters` as
            // {path, query, body} sub-objects, and extractArguments() reads
            // only that shape — so for this POST the fetch URL arrives under
            // `body`. A flat `url` is accepted as a last-resort fallback for a
            // caller that passes parameters unstructured.
            $url = (string) ($resolved['body']['url'] ?? $resolved['query']['url'] ?? $params['url'] ?? '');
            $envelope = self::buildPageTextEnvelope($url, null, $raw, $conversation->id, $this->toolResultCondenser);

            return json_encode($envelope, JSON_UNESCAPED_SLASHES);
        }

        // 123-sandboxed-shell-execution, US1 (research.md D9, FR-014,
        // contracts/run-command.md §2): a command's combined stdout/stderr
        // is untrusted content -- wrapped in an explicit delimiter block
        // (CommandOutputPromptBuilder, deliberately NOT a reuse of
        // untrustedResponseBlock()'s eval-scoring-specific wording) before
        // the tool result reaches the model. Structured fields (status,
        // exit_code, timed_out, output_truncated) are left as plain,
        // unwrapped JSON -- only the free-text output is ever wrapped.
        // The controller's own HTTP response (contracts §1) is completely
        // unaffected -- this transformation happens only here, at the
        // same tool-result layer PAGE_TEXT_OPERATION_ID's envelope above
        // already occupies.
        if ($operationId === self::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID
            || $operationId === self::CODING_WORKSPACE_RUN_CODE_OPERATION_ID) {
            $decodedForCommand = json_decode($raw, true);
            if (is_array($decodedForCommand)) {
                return json_encode(
                    self::buildCommandOutputEnvelope($decodedForCommand),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                );
            }
        }

        return $raw;
    }

    /**
     * Bounded per-action retry for a scheduler-triggered (unattended)
     * execute_operation call: the same operationId/arguments are
     * re-dispatched, same as SpendingCeilingReached's own single-purpose
     * event is fired from one isolated site, up to $retryLimit further
     * times, but only while each failed attempt is transport-level
     * transient (RetryEligibility::isTransient()). Every attempt gets its
     * own ToolInvocation action row, all sharing one attempt_group_id, so
     * an eventual success still leaves the earlier failures visible in
     * the action record rather than hidden behind it.
     *
     * A permission/authorization refusal (UnattendedActionRefusedException)
     * is thrown by executeMetaTool()/handleExecuteOperation() itself,
     * before any dispatch is attempted, and is deliberately left
     * uncaught here -- it unwinds straight past this method to run()'s
     * own outer catch, exactly once, never retried. $activeActionId is
     * taken by reference, not returned, specifically so that unwind still
     * leaves the caller's own copy pointing at the just-opened action --
     * the same variable run()'s own UnattendedActionRefusedException
     * handler already closes Failure for the single-attempt case, so a
     * refusal reached through a retry-eligible operation's first attempt
     * is closed exactly the same way, not left permanently open.
     *
     * @param-out ?string $activeActionId
     * @return array{0: string, 1: ?array, 2: ?string} [the final
     *   attempt's JSON result string, its decoded form, and a
     *   run-failure reason once the failure was never transient or the
     *   retry limit is exhausted -- null while the run should continue
     *   exactly as it does for a single successful (or interactive) tool
     *   call]
     */
    private function dispatchExecuteOperationWithRetry(
        array $arguments,
        Conversation $conversation,
        ?string $runId,
        ?string $currentStepId,
        int $retryLimit,
        ?string &$activeActionId,
        ?string $toolCallId = null,
    ): array {
        $retryGroupId = (string) Str::uuid();
        $attempts = 0;
        $result = '';
        $decoded = null;

        while (true) {
            $activeActionId = null;
            if ($this->runTraceRecorder !== null && $currentStepId !== null) {
                $activeActionId = $this->runTraceRecorder->openAction(
                    $currentStepId,
                    ActionType::ToolInvocation,
                    'execute_operation',
                    $retryGroupId,
                    null,
                    $toolCallId,
                );
            }

            $this->lastOperationDispatchOutcome = null;
            $result = $this->executeMetaTool('execute_operation', $arguments, $conversation, $runId, true);
            $attempts++;
            $decoded = json_decode($result, true);

            $outcome = $this->lastOperationDispatchOutcome ?? ['status' => null];

            // A failed attempt is one the dispatch itself flagged as an
            // error (the executor's own isError/failed-status shape, whose
            // tool result is a plain "Error: ..." string rather than JSON)
            // or whose tool result is an error object -- but never a
            // confirmation pause, which is a marker, not a failure.
            $dispatchError = !empty($outcome['isError'])
                || (is_int($outcome['status'] ?? null) && $outcome['status'] >= 400);
            $errorMessage = (is_array($decoded) && is_string($decoded['error'] ?? null))
                ? $decoded['error']
                : ((is_int($outcome['status'] ?? null) && $outcome['status'] >= 400)
                    ? 'HTTP ' . $outcome['status']
                    : 'dispatch failed');

            $failed = !empty($decoded['__requires_confirmation'] ?? false)
                ? false
                : ($dispatchError || (is_array($decoded) && is_string($decoded['error'] ?? null)));

            if (!$failed) {
                return [$result, $decoded, null];
            }

            if (RetryEligibility::isTransient($outcome) && $attempts <= $retryLimit) {
                if ($this->runTraceRecorder !== null && $activeActionId !== null) {
                    $this->runTraceRecorder->closeAction(
                        $activeActionId,
                        ActionOutcome::Failure,
                        Str::limit($errorMessage, 500),
                    );
                }

                continue;
            }

            $operationId = (string) ($arguments['operationId'] ?? 'execute_operation');
            $reason = sprintf(
                '%s failed after %d attempt(s): %s',
                $operationId,
                $attempts,
                $errorMessage,
            );

            return [$result, $decoded, $reason];
        }
    }

    /**
     * Check if this turn's tool calls were all successful execute_operation
     * calls that changed something. When true, the agent loop can stop
     * without asking the LLM for a summary: the action is done and its
     * result is shown as it is.
     *
     * A read (GET or HEAD) never qualifies. Its result is data the model
     * asked for, either to answer the user in words or to feed the next
     * call (a list of accounts before the transactions of one of them), so
     * the loop has to go on.
     */
    public function allExecuteOperationsSucceeded(array $toolCalls, array $toolResults, ?string $conversationId = null): bool
    {
        if (empty($toolCalls) || empty($toolResults)) {
            return false;
        }

        foreach ($toolCalls as $toolCall) {
            if (($toolCall['function']['name'] ?? '') !== 'execute_operation') {
                return false;
            }
        }

        foreach ($toolResults as $result) {
            // An interrupted call whose outcome is unknown is not a success:
            // the agent must hear about it and check before going on.
            if (!empty($result['outcome_unknown'])) {
                return false;
            }
            $decoded = json_decode($result['content'] ?? '', true);
            if (is_array($decoded) && isset($decoded['error'])) {
                return false;
            }
        }

        foreach ($toolCalls as $toolCall) {
            if ($this->isReadOperationCall($toolCall, $conversationId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an execute_operation call names a host API operation that only
     * reads (GET or HEAD). The method comes from the same two places
     * executeMetaTool() resolved it from: the conversation's operation cache,
     * then the API documentation. An id that is not a host API operation (a
     * capability offering, an external MCP tool) is not a read here.
     */
    private function isReadOperationCall(array $toolCall, ?string $conversationId): bool
    {
        $arguments = $toolCall['function']['arguments'] ?? null;
        if (is_string($arguments)) {
            $arguments = json_decode($arguments, true);
        }
        $operationId = is_array($arguments) ? ($arguments['operationId'] ?? null) : null;
        if (!is_string($operationId) || $operationId === '') {
            return false;
        }

        $method = null;
        if ($conversationId !== null) {
            $method = $this->operationCache->get($conversationId, $operationId)['method'] ?? null;
        }

        if ($method === null) {
            try {
                $details = (array) ApiManager::getOperationDetails($operationId);
            } catch (\Throwable $e) {
                Log::warning('AgentLoopService: could not resolve the method of an executed operation', [
                    'operation_id' => mb_substr($operationId, 0, 255),
                    'class' => $e::class,
                ]);

                return false;
            }
            $method = $details['method'] ?? null;
        }

        return is_string($method) && in_array(strtoupper($method), ['GET', 'HEAD'], true);
    }

    /**
     * Builds a "Known Operations" section for the system prompt.
     *
     * Returns null when the cache has no entries for this conversation.
     * Returns a formatted markdown section with operation details otherwise.
     *
     * @param Conversation $conversation The conversation context
     * @return string|null The formatted section or null if empty
     */
    private function buildKnownOperationsSection(Conversation $conversation): ?string
    {
        $entries = $this->operationCache->getEntries($conversation->id, 20);

        // 109-agent-as-capability (Phase 3/US1, data-model.md §5,
        // research.md D2): eligible capability offerings are
        // unconditionally pre-seeded here, merged in BEFORE the
        // empty($entries) check below -- so a caller with zero cached real
        // operations but >=1 eligible offering still gets a "Known
        // Operations" section on its very first turn, with no prior
        // search_operations call needed (Acceptance Scenario 1).
        $offeringEntries = app(CapabilityCatalogMerger::class)->entriesFor($conversation);
        if (!empty($offeringEntries)) {
            $entries = array_merge($entries, $offeringEntries);
        }

        if (empty($entries)) {
            return null;
        }

        $lines = [];
        $lines[] = '';
        $lines[] = '## Known Operations';
        $lines[] = '';

        foreach ($entries as $entry) {
            $operationId = $entry['operationId'] ?? 'unknown';
            $method = strtoupper($entry['method'] ?? 'GET');
            $path = $entry['path'] ?? '/';
            $summary = $entry['summary'] ?? '';
            $paramSchema = $entry['paramSchema'] ?? null;

            $lines[] = "**{$operationId}** ({$method} {$path})";
            $lines[] = "  - Summary: {$summary}";

            if ($paramSchema && is_array($paramSchema)) {
                $params = json_encode($paramSchema, JSON_UNESCAPED_SLASHES);
                $lines[] = "  - Parameters: {$params}";
            } else {
                $lines[] = "  - Parameters: none";
            }
            $lines[] = '';
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Builds a "Known Helpers" section for the system prompt
     * (098-delegation-protocol, contracts/delegation-protocol-meta-tool.md)
     * -- mirrors buildKnownOperationsSection()'s exact shape. Returns null
     * when the conversation has no bound agent, or that agent has no
     * active assigned helpers.
     */
    private function buildKnownHelpersSection(Conversation $conversation): ?string
    {
        if ($conversation->agent_id === null || $conversation->user_id === null) {
            return null;
        }

        $helpers = app(AgentHelperQuery::class)->helpersFor((string) $conversation->user_id, $conversation->agent_id);

        if ($helpers === null) {
            return null;
        }

        $active = $helpers->filter(fn ($row) => $row->helper_status === 'active');

        if ($active->isEmpty()) {
            return null;
        }

        $lines = [];
        $lines[] = '';
        $lines[] = '## Known Helpers';
        $lines[] = '';

        foreach ($active as $row) {
            $lines[] = "**{$row->helper_agent_id}** — {$row->helper_name}";
            $lines[] = "  - Purpose: {$row->helper_purpose}";
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Builds a "Known Specialists" section for the system prompt
     * (102-router-pattern, Phase 5/US3, contracts/routing-mechanism.md §7)
     * -- mirrors buildKnownHelpersSection()'s exact shape. Returns null
     * when the conversation has no bound agent, no user, or the caller
     * owns no other active agent besides the one currently assigned.
     *
     * Lets the currently-assigned specialist's own turn-time reasoning
     * discover every other real candidate id/name so it can call the
     * existing handoff_to_agent meta-tool (093, unchanged) when the user
     * indicates a poor fit or the topic has shifted -- no new mechanism is
     * introduced. Each candidate's instructions are read from its own
     * current AgentVersion's raw_definition, parsed the same way
     * ConversationAgentDefinitionResolver resolves a bound definition; a
     * candidate whose current version is missing or fails to parse is
     * skipped rather than aborting the whole section.
     *
     * Reconciliation finding (102-router-pattern): the excluded agent must
     * be the conversation's CURRENT effective identity
     * (ConversationHandoff::currentAgentIdentityFor(), the same helper
     * ensureSpecialistAvailable() and Message's own attribution listener
     * already use), never the raw, immutable $conversation->agent_id --
     * that column records only the *original* binding and is never
     * updated by a handoff (093's append-only design, data-model.md §3).
     * Using it here meant that after any handoff (a user correction, a
     * topic-change reassignment, or D7's automatic unavailability
     * fallback), every subsequent turn's system prompt excluded the
     * WRONG agent: the original (no-longer-acting) agent stayed hidden
     * from the list forever, while the actually-acting specialist saw
     * itself listed as one of its own "Known Specialists" -- a target
     * handleHandoffToAgent()'s own cycle check happens to reject if ever
     * actually called, but confusing and wrong to present at all.
     */
    private function buildKnownSpecialistsSection(Conversation $conversation): ?string
    {
        if ($conversation->agent_id === null || $conversation->user_id === null) {
            return null;
        }

        $currentAgentId = ConversationHandoff::currentAgentIdentityFor($conversation)['agent_id'];

        $others = app(AgentQuery::class)->listActiveForUser((string) $conversation->user_id)
            ->reject(fn ($a) => $a->id === $currentAgentId);

        if ($others->isEmpty()) {
            return null;
        }

        $lines = [];
        $lines[] = '';
        $lines[] = '## Known Specialists';
        $lines[] = "If the user indicates the current specialist isn't the right fit, or the conversation's topic has shifted to something better covered below, call handoff_to_agent with the best-matching id.";
        $lines[] = '';

        foreach ($others as $agent) {
            $version = $agent->currentVersion;

            if ($version === null) {
                continue;
            }

            try {
                $instructions = app(AgentDefinitionParser::class)->parse($version->raw_definition)->instructions;
            } catch (\Throwable) {
                continue;
            }

            $lines[] = "**{$agent->id}** — {$agent->name}";
            $lines[] = '  - Focus: '.mb_substr($instructions, 0, 200);
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Builds a "Combined Helper Results" section for the system prompt
     * (099-result-aggregation, contracts/result-aggregation-meta-tool.md
     * §3, data-model.md §5) -- mirrors buildKnownHelpersSection()'s exact
     * "query fresh per call, append only when non-empty" shape. Returns
     * null when no run id is available, or ResultAggregationService::
     * combineForRun() itself returns null (fewer than two delegations on
     * this run have reported a structured result). Recomputed fresh on
     * every call -- never cached -- so a delegation completed mid-turn is
     * reflected on the very next call within the same run.
     *
     * 109-agent-as-capability (FR-003): calls combineForRun() with
     * $callerFacing = true -- this section is injected directly into the
     * CALLING agent's own system prompt, so a capability-offering-
     * originated delegation must never contribute a `helper_agent_name`
     * here, exactly like composeDelegationDisclosure()'s own origin
     * filter (Phase 3). Two or more capability-agent calls completing on
     * the same run, with no delegate_to_helper call involved at all,
     * would otherwise still leak the offered agent's name into this
     * section.
     */
    private function buildCombinedHelperResultsSection(?string $runId): ?string
    {
        if ($runId === null) {
            return null;
        }

        $combined = app(ResultAggregationService::class)->combineForRun($runId, callerFacing: true);

        if ($combined === null) {
            return null;
        }

        $lines = [];
        $lines[] = '';
        $lines[] = '## Combined Helper Results';
        $lines[] = '';
        $lines[] = 'The following facts were produced by your helpers this turn:';

        foreach ($combined['combined_output'] as $key => $value) {
            $contributorNames = [];
            foreach ($combined['contributors'] as $contributor) {
                if (is_array($contributor['output'] ?? null) && array_key_exists($key, $contributor['output'])) {
                    $contributorNames[] = $contributor['helper_agent_name'] ?? 'a retired agent';
                }
            }

            $quotedNames = implode(', ', array_map(fn ($name) => "\"{$name}\"", $contributorNames));
            $lines[] = "- {$key}: ".json_encode($value)." (from {$quotedNames})";
        }

        if (!empty($combined['conflicts'])) {
            $lines[] = '';
            $lines[] = '⚠ Conflicting values — not resolved automatically:';

            foreach ($combined['conflicts'] as $conflict) {
                $valueParts = array_map(
                    fn ($entry) => json_encode($entry['value'])." (from \"{$entry['helper_agent_name']}\")",
                    $conflict['values'],
                );
                $lines[] = "- {$conflict['key']}: ".implode(' vs ', $valueParts);
            }
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Builds a "Task Progress" section for the system prompt
     * (103-manager-agent, research.md D9, data-model.md §4/§2's
     * accepted_summary column) -- mirrors buildKnownHelpersSection()/
     * buildCombinedHelperResultsSection()'s exact "query fresh per call,
     * append only when non-empty" shape. Returns null when
     * $managedTaskId is null (every conversation outside a managed task)
     * or the task has no parts yet (before the first plan_parts call).
     *
     * Lists every part's own sequence/description/current state, and --
     * for accepted parts only -- the part's own accepted_summary (never
     * the full result_output, the same "summary, not raw content" choice
     * buildCombinedHelperResultsSection() already makes for its own
     * contributors view), plus the shortfall reason for a part reported
     * as a shortfall. This is what keeps FR-014's "track the state of
     * every part" and FR-007's "assemble a single coherent response"
     * reliable across a long task's many RunManagedTaskStepJob
     * invocations even once the generic condensation/tool_result_
     * condensation config (unmodified, still applying underneath) has
     * trimmed early assign_part/accept_part tool-result messages out of
     * the raw history -- without this section, a manager many rounds in
     * could lose sight of an already-accepted part's own summary and
     * either omit it from finalize_task's own final_response or,
     * short of the server-side guard (D4) refusing it outright, reason
     * as though the part were still open.
     *
     * The assembled section is passed through ContentSanitizer::
     * truncate() against llm-client.manager.context_budget_bytes (default
     * 24576) so the manager's own accumulating context cannot grow
     * unboundedly across a long task -- the same concern 099's own
     * combined-results view already solved for a single run. When
     * truncation actually occurred (ContentSanitizer::isTruncated()),
     * append one explicit line noting that some part summaries may have
     * been dropped from this section specifically -- not that those
     * parts' own state changed -- since a truncated *prompt section* must
     * never be mistaken for a lost *database* record (GET
     * /managed-tasks/{id}/parts remains the authoritative source).
     */
    private function buildManagedTaskProgressSection(?string $managedTaskId): ?string
    {
        if ($managedTaskId === null) {
            return null;
        }

        $parts = ManagedTaskPart::where('managed_task_id', $managedTaskId)
            ->orderBy('sequence')
            ->get();

        if ($parts->isEmpty()) {
            return null;
        }

        $lines = [];
        $lines[] = '';
        $lines[] = '## Task Progress';
        $lines[] = '';

        foreach ($parts as $part) {
            $lines[] = "**Part {$part->sequence}** ({$part->id}) — {$part->state}";
            $lines[] = "  - Description: {$part->description}";

            if ($part->state === 'accepted' && $part->accepted_summary !== null) {
                $lines[] = "  - Accepted result: {$part->accepted_summary}";
            }

            if ($part->state === 'reported_as_shortfall' && $part->shortfall_reason !== null) {
                $lines[] = "  - Shortfall: {$part->shortfall_reason}";
            }
        }

        $section = implode(PHP_EOL, $lines);

        $sanitizer = app(ContentSanitizer::class);
        $cap = (int) config('llm-client.manager.context_budget_bytes', 24576);
        $truncated = $sanitizer->truncate($section, $cap);

        if ($sanitizer->isTruncated($truncated)) {
            $truncated .= PHP_EOL . PHP_EOL
                . '(This progress section was truncated to fit the context budget -- some parts\' summaries above may be incomplete or missing. This does not change any part\'s actual state; see GET /managed-tasks/{id}/parts for the authoritative record.)';
        }

        return $truncated;
    }

    /**
     * 108-shared-task-workspace (US1, contracts/task-workspace-meta-tool.md
     * §2, research.md D6). Mirrors buildManagedTaskProgressSection()'s
     * exact shape (null early-return, implode(PHP_EOL, $lines),
     * ContentSanitizer::truncate() against its own independently-sized
     * config cap, isTruncated()-gated notice) -- but for the WIDENED
     * audience task-workspace-meta-tool.md §1's own gate uses (the
     * manager's own conversation AND every helper conversation nested
     * under a managed task's tree), not the manager-only audience the
     * progress section keeps. Entries render strictly oldest-first and
     * are never reordered on read (US5/FR-010 forbids promoting a
     * contradicted entry).
     */
    private function buildSharedTaskWorkspaceSection(?string $managedTaskId): ?string
    {
        if ($managedTaskId === null) {
            return null;
        }

        $entries = TaskWorkspaceEntry::where('managed_task_id', $managedTaskId)
            ->orderBy('created_at')
            ->get();

        if ($entries->isEmpty()) {
            return null;
        }

        $agentIds = $entries->pluck('author_agent_id')->filter()->unique()->values()->all();
        $names = empty($agentIds) ? [] : Agent::whereIn('id', $agentIds)->pluck('name', 'id')->all();

        $lines = [];
        $lines[] = '';
        $lines[] = '## Shared Task Notes';
        $lines[] = '';

        foreach ($entries as $entry) {
            $authorName = $names[$entry->author_agent_id] ?? $entry->author_agent_id;
            $timestamp = $entry->created_at?->utc()->format('Y-m-d H:i') . ' UTC';
            $lines[] = "- [{$timestamp}, {$authorName}]: {$entry->content}";
        }

        $section = implode(PHP_EOL, $lines);

        $sanitizer = app(ContentSanitizer::class);
        $cap = (int) config('llm-client.task_workspace.context_budget_bytes', 8192);
        $truncated = $sanitizer->truncate($section, $cap);

        if ($sanitizer->isTruncated($truncated)) {
            $truncated .= PHP_EOL . PHP_EOL
                . '(This section was truncated to fit the context budget -- see GET /managed-tasks/{id}/workspace for the authoritative full record.)';
        }

        return $truncated;
    }

    /**
     * Build the auto-retrieved memory section for injection into the system prompt.
     * Uses AutoMemoryRetriever when available, falls back to PreferenceInjector.
     *
     * @return string|null The formatted memory section or null if empty
     */
    private function buildAutoMemorySection(Conversation $conversation): ?string
    {
        $lastUserMessage = $this->getLastUserMessage($conversation);

        if ($this->autoMemoryRetriever && $this->autoMemoryRetriever->isEnabled() && $lastUserMessage) {
            $userId = (string) $conversation->user_id;
            // Must match how every other memory call site derives agent_id
            // (:1162, :1208, :1245, :1279) — MemoryService::search() filters on
            // agent_id alone, so a shared literal like 'default' would both miss
            // entries written under the conversation-id fallback and pool every
            // characterless conversation, across users, under one key.
            $agentId = (string) ($conversation->character ?? $conversation->id);
            $turnKey = sprintf('%s:%s', $conversation->id, $lastUserMessage->id);
            $query = $lastUserMessage->content;

            // retrieveWithMetrics() delegates to retrieve() and records latency,
            // tokens, and degradation events on cache misses only.
            $result = $this->autoMemoryRetriever->retrieveWithMetrics($turnKey, $userId, $agentId, $query);
            $section = $this->autoMemoryRetriever->formatInjectionSection($result);

            if (!$section->isEmpty()) {
                return "\n" . $section->rawText;
            }

            return null;
        }

        // Fallback: use PreferenceInjector when AutoMemoryRetriever is unavailable
        $preferenceSection = $this->preferenceInjector->assemble((string) $conversation->user_id);
        return $preferenceSection;
    }

    /**
     * Get the most recent user message in a conversation. A decision typed
     * at a task's budget ceiling ("continue steps=20") is stored as a user
     * message but is not a request, so it is skipped: a resumed task keeps
     * routing and recalling memory on what the user actually asked.
     */
    private function getLastUserMessage(Conversation $conversation): ?Message
    {
        $messages = Message::where('conversation_id', $conversation->id)
            ->where('role', 'user')
            ->latest('created_at')
            ->cursor();

        foreach ($messages as $message) {
            $toolData = is_array($message->tool_data) ? $message->tool_data : [];
            if (($toolData['origin'] ?? null) !== AgentQuestion::ORIGIN_TASK_BUDGET) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Build the conversation history portion of the payload — everything except
     * the system message.
     *
     * Split out from buildMessagesPayload() so background work (chunk
     * pre-warming) can partition and hash exactly the array the request path
     * partitions, without paying for system-prompt assembly. Reading the Message
     * rows directly is not equivalent: tool calls expand into separate tool
     * result entries here, so a naive read produces different chunk boundaries.
     *
     * @return list<array{role: string, content: string|null, tool_calls?: array, tool_call_id?: string}>
     */
    public function buildHistoryMessages(Conversation $conversation): array
    {
        $dbMessages = Message::where('conversation_id', $conversation->id)
            ->orderBy('created_at')
            ->get();

        $payload = [];

        foreach ($dbMessages as $msg) {
            // A question shown to the user, a notice about it, and the
            // user's answer exist only in the conversation: the model gets
            // the outcome once, as the ask_user call's result.
            if (is_array($msg->tool_data)
                && in_array($msg->tool_data['kind'] ?? null, AgentQuestionService::CONVERSATION_ONLY_KINDS, true)
            ) {
                continue;
            }

            if ($msg->tool_data && !empty($msg->tool_data['tool_calls'])) {
                // Assistant message with tool calls
                $assistantMsg = [
                    'role' => 'assistant',
                    'content' => $msg->content ?: null,
                    'tool_calls' => $msg->tool_data['tool_calls'],
                ];
                $payload[] = $assistantMsg;

                // Tool result messages
                if (!empty($msg->tool_data['tool_results'])) {
                    foreach ($msg->tool_data['tool_results'] as $result) {
                        $payload[] = [
                            'role' => 'tool',
                            'tool_call_id' => $result['tool_call_id'],
                            'content' => $result['content'],
                        ];
                    }
                }
            } else {
                // Regular message (user, assistant text, system)
                $payload[] = [
                    'role' => strtolower($msg->role),
                    'content' => $msg->content,
                ];
            }
        }

        return $payload;
    }

    public function buildMessagesPayload(Conversation $conversation, ?string $runId = null): array
    {
        $payload = [];

        $systemPrompt = config('llm-client.agent_loop.system_prompt', '');

        // Append auto-retrieved memory section (replaces PreferenceInjector + episodic recall).
        // Falls back to PreferenceInjector when AutoMemoryRetriever is not wired.
        if ($conversation->user_id !== null) {
            $memorySection = $this->buildAutoMemorySection($conversation);
            if ($memorySection !== null) {
                $systemPrompt .= $memorySection;
            }
        }

        // Append "Known Operations" section when cache has entries
        $knownOpsSection = $this->buildKnownOperationsSection($conversation);
        if ($knownOpsSection !== null) {
            $systemPrompt .= $knownOpsSection;
        }

        // Append "Known Helpers" section when the bound agent has at
        // least one active assigned helper (098-delegation-protocol).
        $knownHelpersSection = $this->buildKnownHelpersSection($conversation);
        if ($knownHelpersSection !== null) {
            $systemPrompt .= $knownHelpersSection;
        }

        // Append "Known Specialists" section when the caller owns at
        // least one other active agent besides the one already assigned
        // (102-router-pattern, contracts §7) -- lets the acting agent's
        // own turn-time reasoning discover a mid-conversation reassignment
        // target for the existing handoff_to_agent meta-tool (093).
        $knownSpecialistsSection = $this->buildKnownSpecialistsSection($conversation);
        if ($knownSpecialistsSection !== null) {
            $systemPrompt .= $knownSpecialistsSection;
        }

        // Append "Combined Helper Results" section when the current run
        // has two or more delegations reporting a structured result
        // (099-result-aggregation, research.md D5). $runId is the caller's
        // own already-in-scope run id (run()/resumeSync()/the streaming
        // dispatch path) -- not read from the ambient Context 'run_id'
        // slot, since that slot is not reliably cleared between calls in
        // every caller (e.g. metrics-only reconstruction callers) and
        // reading it here would risk attributing one call's combined
        // section to a stale, unrelated run.
        $combinedHelperResultsSection = $this->buildCombinedHelperResultsSection($runId);
        if ($combinedHelperResultsSection !== null) {
            $systemPrompt .= $combinedHelperResultsSection;
        }

        // Append "Task Progress" section for a managed-task conversation
        // (103-manager-agent, research.md D9) -- $managedTaskId is looked
        // up from $conversation only when channel === 'managed-task', the
        // same "outside the mechanism, contributes nothing" shape every
        // other channel-gated section here already has (Grounding note
        // item 8). ManagedTask.conversation_id is unique, so this is a
        // single indexed lookup, not a query per part.
        $managedTaskId = $conversation->channel === 'managed-task'
            ? ManagedTask::where('conversation_id', $conversation->id)->value('id')
            : null;
        $managedTaskProgressSection = $this->buildManagedTaskProgressSection($managedTaskId);
        if ($managedTaskProgressSection !== null) {
            $systemPrompt .= $managedTaskProgressSection;
        }

        // Append "Shared Task Notes" section (108-shared-task-workspace,
        // research.md D5/D6) for the WIDENED audience -- the manager's own
        // conversation AND every helper conversation nested under a
        // managed task's tree. Deliberately a SEPARATE, independently
        // resolved value from $managedTaskId above (Grounding note item
        // 6): that local is null for every helper conversation (it is
        // gated on channel === 'managed-task', true only for the manager's
        // own conversation), so reusing it here would silently exclude
        // every helper conversation from ever seeing this section --
        // reintroducing 103's manager-only gate through the back door.
        $sharedWorkspaceTaskId = $this->taskWorkspaceQuery->resolveManagedTaskIdForConversation($conversation->id);
        $sharedTaskWorkspaceSection = $this->buildSharedTaskWorkspaceSection($sharedWorkspaceTaskId);
        if ($sharedTaskWorkspaceSection !== null) {
            $systemPrompt .= $sharedTaskWorkspaceSection;
        }

        if (!empty($systemPrompt)) {
            $payload[] = [
                'role' => 'system',
                'content' => $systemPrompt,
            ];
        }

        return array_merge($payload, $this->buildHistoryMessages($conversation));
    }

    /**
     * Stream the run's open step's model call again (a resume of a lost
     * stream call): the same step, a new model-request action on it,
     * the partial reply row reused, dispatched as an `AgentStreamStepJob`
     * with the run's handed-off dispatch id. No new budget step is claimed:
     * the step was claimed when it was first opened.
     */
    public function redispatchOpenStep(Conversation $conversation, string $runId, string $stepId, int $iteration, ?string $partialMessageId): void
    {
        $previousTaskBudgetId = Context::get('task_budget_id');

        try {
            $this->enterTaskBudgetContext($conversation);

            if ($this->cancelCauseFor($runId) !== null) {
                $this->closeCancelledRun($conversation, $runId, $stepId);

                return;
            }

            // The step was claimed when it was first opened, so the repeat
            // claims nothing; the task must still be running and under its
            // spend ceiling.
            $budgetDecision = app(TaskBudgetGate::class)->beforeReclaimedStep($conversation, $runId);
            if ($budgetDecision->isStop()) {
                $this->stopAtTaskBudget($conversation, $budgetDecision, $runId, $stepId, $iteration, 'stream');

                return;
            }

            $decision = app(DegradationGate::class)->forRun($runId);
            $tools = $this->buildToolsPayload($decision->withheldTools, $conversation);
            $formattedTools = $this->formatTools($conversation, $tools);
            $trimmed = $this->applyContextWindowTrim($conversation, $this->buildMessagesPayload($conversation, $runId), null, $decision);
            $formatted = $this->formatMessages($conversation, $trimmed);

            $this->dispatchStreamRequest(
                $conversation,
                $formatted['messages'],
                $formattedTools,
                $iteration,
                $formatted['system'],
                null,
                $runId,
                null,
                $decision->effectiveModel,
                $decision->effectiveServerId,
                existingStepId: $stepId,
                partialMessageId: $partialMessageId,
            );
        } finally {
            $this->restoreTaskBudgetContext($previousTaskBudgetId);
        }
    }

    private function dispatchStreamRequest(
        Conversation $conversation,
        array $messages,
        array $tools,
        int $iteration,
        string $system = '',
        ?string $responseFormat = null,
        ?string $runId = null,
        ?array $reshapeTuple = null,
        ?string $modelOverride = null,
        ?string $serverIdOverride = null,
        ?string $existingStepId = null,
        ?string $partialMessageId = null,
    ): void {
        // A rung's substitute_server_id, when set, must actually change
        // dispatch (085-graceful-degradation, research.md D4a) — a
        // since-deleted substitute falls back to the conversation's own
        // server, never throws. EndpointResolver reads the resolved
        // $server's own provider_type internally, so no separate provider
        // type override is needed here (unlike callLlmSync()).
        $server = $serverIdOverride !== null
            ? (Server::find($serverIdOverride) ?? $conversation->server)
            : Server::find($conversation->server_id);
        $resolver = app(EndpointResolver::class);

        $body = new \stdClass();
        $body->temperature = 1.0;
        $body->model = $modelOverride ?? $conversation->model;
        $body->stream = true;
        $body->messages = $messages;

        // Include system prompt for providers that support it (Anthropic)
        if ($system !== '') {
            $body->system = $system;
        }

        // Include response_format for JSON mode support
        if (isset($responseFormat) && $responseFormat !== null) {
            $body->response_format = $responseFormat;
        }

        if (!empty($tools)) {
            $body->tools = $tools;
        }

        $request = new HttpRequest();
        $request->url = $resolver->urlFor($server, Operation::ChatStream);
        $request->method = "POST";
        $request->headers = $resolver->headersFor($server, Operation::ChatStream);
        $request->body = $body;

        Log::info('AgentLoopService: sending request to LLM', [
            'url' => $request->url,
            'model' => $body->model,
            'iteration' => $iteration,
            'tools_count' => count($tools),
            'messages_count' => count($messages),
            'body' => json_encode($body, JSON_PRETTY_PRINT),
        ]);

        // Open a step for this streaming model call — the single funnel every
        // streaming dispatch passes through. This deliberately includes queue
        // wait in the step's duration.
        $stepId = null;
        $attemptGroupId = (string) Str::uuid();
        $actionId = null;
        if ($this->runTraceRecorder !== null && $runId !== null) {
            if ($existingStepId !== null) {
                // A resume repeating a lost call re-enters its open step.
                $stepId = $existingStepId;
            } else {
                // Derive step position from 1 + COUNT(*) for the run.
                $stepId = $this->runTraceRecorder->openStep($runId, null, $attemptGroupId);

                // C1: the step is checkpointed open, carrying its loop
                // iteration.
                if ($stepId !== null) {
                    $this->checkpoint(fn () => app(RunCheckpoint::class)->openStep($runId, $stepId, $iteration));
                }
            }

            // Write context reshape action retroactively if trim ran before step creation.
            if ($reshapeTuple !== null && $stepId !== null) {
                $this->runTraceRecorder->recordCompletedAction(
                    $stepId,
                    \ClarionApp\LlmClient\ValueObjects\ActionType::ContextReshape,
                    \ClarionApp\LlmClient\ValueObjects\ActionOutcome::Success,
                    $reshapeTuple['started_at'],
                    $reshapeTuple['ended_at'],
                    'window_trim',
                    $attemptGroupId,
                    null,
                    null,
                    $reshapeTuple['content'] ?? null,
                );
            }

            // Open LLM request action — spans from dispatch to finish().
            if ($stepId !== null) {
                $actionId = $this->runTraceRecorder->openAction(
                    $stepId,
                    \ClarionApp\LlmClient\ValueObjects\ActionType::LlmRequest,
                    $conversation->model,
                    $attemptGroupId,
                );
            }
        }

        // The dispatch id is minted at C0 (openRun) and stored on the run
        // row; a run that predates the column gets one minted here so the
        // lease claim can match it.
        $dispatchId = null;
        if ($runId !== null) {
            $runRow = DB::table('agent_runs')->where('id', $runId)->first(['dispatch_id']);
            $dispatchId = $runRow !== null && $runRow->dispatch_id !== null
                ? (string) $runRow->dispatch_id
                : (string) Str::uuid();
            if ($runRow === null || $runRow->dispatch_id === null) {
                DB::table('agent_runs')->where('id', $runId)->update(['dispatch_id' => $dispatchId]);
            }
        }

        $data = [
            'conversation_id' => (string) $conversation->id,
            'iteration' => $iteration,
            'run_id' => $runId,
            'step_id' => $stepId,
            'action_id' => $actionId,
            'dispatch_id' => $dispatchId,
        ];
        if ($existingStepId !== null) {
            // The repeated call reuses the stream's partial reply row
            // and re-enters a step already claimed.
            $data['partial_message_id'] = $partialMessageId;
            $data['repeat_of_claimed_step'] = true;
        }

        AgentStreamStepJob::dispatch($request, $data);
    }

    private function getOrCreateSession(Conversation $conversation): McpSession
    {
        $session = McpSession::where('user_id', $conversation->user_id)->first();
        if (!$session) {
            $session = McpSession::create([
                'user_id' => $conversation->user_id,
                'protocol_version' => '2025-03-26',
            ]);
        }
        return $session;
    }

    private function extractResultContent(array $result): string
    {
        if (!empty($result['content'])) {
            return $result['content'][0]['text'] ?? json_encode($result['content']);
        }
        return json_encode($result);
    }

    /**
     * Handle the propose_declarative_memory tool call.
     *
     * Returns a __requires_confirmation marker so the agent loop pauses
     * and awaits user confirmation. Nothing is persisted at this point.
     */
    private function handleProposeDeclarativeMemory(array $arguments, Conversation $conversation): string
    {
        $type = $arguments['type'] ?? '';
        $content = $arguments['content'] ?? '';
        $existingId = $arguments['existingId'] ?? null;

        if (!in_array($type, ['fact', 'preference', 'rule'], true)) {
            return json_encode(['error' => 'Invalid type. Must be fact, preference, or rule']);
        }

        if ($content === '') {
            return json_encode(['error' => 'content is required']);
        }

        // Return __requires_confirmation marker with confirmation_type: 'declarative_memory'
        // This is transient — nothing is persisted yet
        return json_encode([
            '__requires_confirmation' => true,
            'confirmation_type' => 'declarative_memory',
            'type' => $type,
            'content' => $content,
            'existingId' => $existingId,
        ]);
    }

    /**
     * Hand this conversation off to a different agent (093-agent-handoff,
     * contracts §1). This phase's own deliberately minimal body — checks 1,
     * 3, and 7 only (agent_id presence, existence/ownership, and the write
     * itself). Checks 2 (system-owned conversation guard), 4 (activation),
     * 5 (chain membership/cycle), and 6 (chain bound) are added by later
     * phases as new early-return checks inserted into this same method,
     * never rewriting this phase's own checks.
     */
    private function handleHandoffToAgent(array $arguments, Conversation $conversation): string
    {
        $targetAgentId = $arguments['agent_id'] ?? null;
        if (empty($targetAgentId)) {
            return json_encode(['error' => 'agent_id is required']);
        }

        if ($conversation->user_id === null) {
            return json_encode(['error' => 'Handoff is not available for this conversation.']);
        }

        $target = app(AgentQuery::class)->findAgent($conversation->user_id, $targetAgentId);
        if ($target === null) {
            return json_encode(['error' => 'Agent not found or not available to hand off to.']);
        }

        if ($target->is_active === false) {
            return json_encode(['error' => "The agent \"{$target->name}\" is deactivated and cannot receive a handoff."]);
        }

        $chainMembers = ConversationHandoff::where('conversation_id', $conversation->id)
            ->pluck('to_agent_id')
            ->push($conversation->agent_id)
            ->filter()
            ->all();
        if (in_array($target->id, $chainMembers, true)) {
            return json_encode(['error' => "This conversation has already been handled by \"{$target->name}\" — handing off to it again would create a loop."]);
        }

        $chainLength = ConversationHandoff::where('conversation_id', $conversation->id)->count();
        if ($chainLength >= config('llm-client.handoff.max_chain_length', 5)) {
            return json_encode(['error' => "This conversation has reached its handoff limit ({$chainLength}) and cannot be handed off again."]);
        }

        $handoff = $this->writeHandoffRow($conversation, $target);

        return json_encode([
            'success' => true,
            'handed_off_to' => $target->name,
            'agent_id' => $target->id,
        ]);
    }

    /**
     * The write $handleHandoffToAgent() and $ensureSpecialistAvailable()
     * both share (102-router-pattern, contracts §5): compute the chain's
     * next position from its current tail, then create the
     * ConversationHandoff row. $reason distinguishes an ordinary,
     * agent-initiated handoff (null, unchanged behavior) from an automatic
     * unavailability fallback ('unavailable', D7).
     */
    private function writeHandoffRow(Conversation $conversation, Agent $target, ?string $reason = null): ConversationHandoff
    {
        $from = ConversationHandoff::where('conversation_id', $conversation->id)
            ->orderByDesc('position')
            ->value('to_agent_id') ?? $conversation->agent_id;
        $position = 1 + ConversationHandoff::where('conversation_id', $conversation->id)->count();

        return ConversationHandoff::create([
            'conversation_id' => $conversation->id,
            'position' => $position,
            'from_agent_id' => $from,
            'to_agent_id' => $target->id,
            'to_agent_version_id' => $target->current_version_id,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    /**
     * Hand a self-contained task to one of this conversation's own
     * assigned helpers (098-delegation-protocol, contracts/
     * delegation-protocol-meta-tool.md). Presence-checks
     * `helper_agent_id`/`task` (mirrors handleHandoffToAgent()'s own
     * `agent_id` presence check above) and delegates the real work to
     * DelegationService::delegate() -- eligibility, isolation, and the
     * nested run() call all live there.
     */
    private function handleDelegateToHelper(array $arguments, Conversation $conversation): string
    {
        $helperAgentId = $arguments['helper_agent_id'] ?? null;
        if (empty($helperAgentId)) {
            return json_encode(['error' => 'helper_agent_id is required']);
        }

        $task = $arguments['task'] ?? null;
        if (empty($task)) {
            return json_encode(['error' => 'task is required']);
        }

        $context = $arguments['context'] ?? null;

        $result = app(DelegationService::class)->delegate($conversation, $helperAgentId, $task, $context);

        return json_encode($result);
    }

    /**
     * 103-manager-agent (US1, contracts/manager-agent-meta-tools.md §1).
     * Only ever reached inside a channel === 'managed-task' conversation
     * (buildToolsPayload() gates plan_parts on exactly that), so a missing
     * ManagedTask row here means something has gone wrong with that gate
     * rather than an ordinary refusal a model is expected to see routinely.
     */
    private function handlePlanParts(array $arguments, Conversation $conversation): string
    {
        $managedTask = ManagedTask::where('conversation_id', $conversation->id)->first();
        if ($managedTask === null) {
            return json_encode(['error' => 'not_a_managed_task', 'message' => 'plan_parts is only usable inside a managed task.']);
        }

        $parts = $arguments['parts'] ?? null;
        if (empty($parts) || !is_array($parts)) {
            return json_encode(['error' => 'parts is required']);
        }

        $descriptions = [];
        foreach ($parts as $part) {
            $description = is_array($part) ? ($part['description'] ?? null) : null;
            if (empty($description)) {
                return json_encode(['error' => 'each part requires a description']);
            }
            $descriptions[] = $description;
        }

        $created = app(ManagerService::class)->planParts($managedTask, $descriptions);

        return json_encode(array_map(fn (ManagedTaskPart $p) => [
            'part_id' => $p->id,
            'sequence' => $p->sequence,
            'description' => $p->description,
        ], $created));
    }

    /**
     * 103-manager-agent (US1, contracts/manager-agent-meta-tools.md §2).
     * Pulls required args exactly as handleDelegateToHelper() does, then
     * delegates the real work -- including the full FR-014/FR-009
     * transactional guard -- to ManagerService::assignPart().
     */
    private function handleAssignPart(array $arguments, Conversation $conversation): string
    {
        $managedTask = ManagedTask::where('conversation_id', $conversation->id)->first();
        if ($managedTask === null) {
            return json_encode(['error' => 'not_a_managed_task', 'message' => 'assign_part is only usable inside a managed task.']);
        }

        $partId = $arguments['part_id'] ?? null;
        if (empty($partId)) {
            return json_encode(['error' => 'part_id is required']);
        }

        $helperAgentId = $arguments['helper_agent_id'] ?? null;
        if (empty($helperAgentId)) {
            return json_encode(['error' => 'helper_agent_id is required']);
        }

        $task = $arguments['task'] ?? null;
        if (empty($task)) {
            return json_encode(['error' => 'task is required']);
        }

        $context = $arguments['context'] ?? null;

        $part = ManagedTaskPart::where('managed_task_id', $managedTask->id)->where('id', $partId)->first();
        if ($part === null) {
            return json_encode(['error' => 'unknown_part', 'message' => 'The named part could not be found for this managed task.']);
        }

        $result = app(ManagerService::class)->assignPart($managedTask, $part, $helperAgentId, $task, $context);

        return json_encode($result);
    }

    /**
     * 103-manager-agent (US2, contracts/manager-agent-meta-tools.md §3).
     * Pulls the required arg exactly as handlePlanParts()/handleAssignPart()
     * do, then surfaces ManagerService::acceptPartRefusal()'s own
     * structured refusal reason directly (the same guard acceptPart()
     * itself consults) before ever calling the void acceptPart() write.
     */
    private function handleAcceptPart(array $arguments, Conversation $conversation): string
    {
        $managedTask = ManagedTask::where('conversation_id', $conversation->id)->first();
        if ($managedTask === null) {
            return json_encode(['error' => 'not_a_managed_task', 'message' => 'accept_part is only usable inside a managed task.']);
        }

        $partId = $arguments['part_id'] ?? null;
        if (empty($partId)) {
            return json_encode(['error' => 'part_id is required']);
        }

        $part = ManagedTaskPart::where('managed_task_id', $managedTask->id)->where('id', $partId)->first();
        if ($part === null) {
            return json_encode(['error' => 'unknown_part', 'message' => 'The named part could not be found for this managed task.']);
        }

        $refusal = app(ManagerService::class)->acceptPartRefusal($part);
        if ($refusal !== null) {
            return json_encode($refusal);
        }

        app(ManagerService::class)->acceptPart($managedTask, $part);

        return json_encode(['part_id' => $part->id, 'state' => 'accepted']);
    }

    /**
     * 103-manager-agent (US5, contracts/manager-agent-meta-tools.md §4).
     * Pulls the required args exactly as handlePlanParts()/
     * handleAssignPart()/handleAcceptPart() do, then surfaces
     * ManagerService::reportShortfallRefusal()'s own structured refusal
     * reason directly (the same "already finalized" guard
     * admitAssignmentRound() and acceptPartRefusal() both consult) before
     * ever calling the void reportShortfall() write.
     */
    private function handleReportShortfall(array $arguments, Conversation $conversation): string
    {
        $managedTask = ManagedTask::where('conversation_id', $conversation->id)->first();
        if ($managedTask === null) {
            return json_encode(['error' => 'not_a_managed_task', 'message' => 'report_shortfall is only usable inside a managed task.']);
        }

        $partId = $arguments['part_id'] ?? null;
        if (empty($partId)) {
            return json_encode(['error' => 'part_id is required']);
        }

        $reason = $arguments['reason'] ?? null;
        if (empty($reason)) {
            return json_encode(['error' => 'reason is required']);
        }

        $part = ManagedTaskPart::where('managed_task_id', $managedTask->id)->where('id', $partId)->first();
        if ($part === null) {
            return json_encode(['error' => 'unknown_part', 'message' => 'The named part could not be found for this managed task.']);
        }

        $refusal = app(ManagerService::class)->reportShortfallRefusal($part);
        if ($refusal !== null) {
            return json_encode($refusal);
        }

        app(ManagerService::class)->reportShortfall($managedTask, $part, $reason);

        return json_encode(['part_id' => $part->id, 'state' => 'reported_as_shortfall']);
    }

    /**
     * 103-manager-agent (US3, contracts/manager-agent-meta-tools.md §5).
     * Pulls the required arg exactly as handlePlanParts()/handleAssignPart()/
     * handleAcceptPart() do, then surfaces ManagerService::finalizeRefusal()'s
     * own structured refusal reason directly (the same guard finalize()
     * itself consults) before ever calling the void finalize() write.
     */
    private function handleFinalizeTask(array $arguments, Conversation $conversation): string
    {
        $managedTask = ManagedTask::where('conversation_id', $conversation->id)->first();
        if ($managedTask === null) {
            return json_encode(['error' => 'not_a_managed_task', 'message' => 'finalize_task is only usable inside a managed task.']);
        }

        $finalResponse = $arguments['final_response'] ?? null;
        if (empty($finalResponse)) {
            return json_encode(['error' => 'final_response is required']);
        }

        $shortfallNote = $arguments['shortfall_note'] ?? null;

        $refusal = app(ManagerService::class)->finalizeRefusal($managedTask, $shortfallNote);
        if ($refusal !== null) {
            return json_encode($refusal);
        }

        app(ManagerService::class)->finalize($managedTask, $finalResponse, $shortfallNote);
        $managedTask->refresh();

        return json_encode(['managed_task_id' => $managedTask->id, 'status' => $managedTask->status]);
    }

    /**
     * 108-shared-task-workspace (US1, contracts/task-workspace-meta-tool.md
     * §1). Only ever reached when buildToolsPayload() has actually
     * injected record_task_note (resolveManagedTaskIdForConversation()
     * !== null for this exact conversation) -- a null resolution here
     * would mean a race against the task's own forced-finalize between
     * tool injection and this call, handled defensively rather than
     * assumed unreachable (research.md D5's own liveness argument).
     *
     * The empty-content check runs BEFORE the task_concluded check (the
     * contract's own ordering) using the identical ContentSanitizer::
     * truncate() call TaskWorkspaceService::recordEntry() itself makes --
     * deliberately duplicated rather than shared, mirroring
     * handleFinalizeTask()'s own "compute the refusal check, then call
     * the write separately" shape above.
     */
    private function handleRecordTaskNote(array $arguments, Conversation $conversation): string
    {
        $managedTaskId = $this->taskWorkspaceQuery->resolveManagedTaskIdForConversation($conversation->id);
        if ($managedTaskId === null) {
            return json_encode(['error' => 'not_a_managed_task', 'message' => 'record_task_note is only usable inside a managed task.']);
        }

        $content = (string) ($arguments['content'] ?? '');
        $truncated = app(ContentSanitizer::class)->truncate($content, (int) config('llm-client.task_workspace.max_entry_bytes'));
        if ($truncated === '') {
            return json_encode(['error' => 'empty_content', 'message' => 'content must not be empty.']);
        }

        $managedTask = ManagedTask::find($managedTaskId);
        $entry = $managedTask !== null
            ? app(TaskWorkspaceService::class)->recordEntry($managedTask, $conversation->agent_id, $content)
            : null;

        if ($entry === null) {
            return json_encode(['error' => 'task_concluded', 'message' => 'This task has already concluded; its shared workspace is no longer available.']);
        }

        return json_encode(['entry_id' => $entry->id, 'recorded_at' => $entry->created_at?->toJSON()]);
    }

    /**
     * 101-parallel-subagent-execution (US1, contracts §1, Grounding note
     * item 6): scans one iteration's own tool_calls for delegate_to_helper
     * entries ahead of either of run()'s/resumeSync()'s per-tool-call
     * loops actually reaching any of them. Zero or one such entries take
     * the existing inline path completely unchanged -- this returns null
     * and DelegationService::delegateBatch() is never called (US1 AC3,
     * "zero added latency"). Two or more are dispatched together via one
     * delegateBatch() call with the full ordered set; the returned
     * per-call results (keyed by tool_call_id, contracts §1) are threaded
     * back into each delegate_to_helper call's own original loop position
     * by the caller -- every other tool call in the same iteration still
     * executes through the unmodified loop body, unaffected.
     *
     * 103-manager-agent (research.md D2, Grounding note item 6): widened
     * to count assign_part calls alongside delegate_to_helper ones -- both
     * feed the SAME DelegationService::delegateBatch() call, so a turn
     * mixing the two types (in any combination, 2+ total) is dispatched
     * together in exactly one delegateBatch() call, never two. An
     * assign_part entry is admitted through ManagerService::
     * admitAssignmentRound() (the identical guard assignPart()'s own solo
     * path uses) BEFORE being added to the merged calls array -- a call
     * refused at that stage never reaches delegateBatch() at all, and its
     * refusal is returned directly, keyed by its own tool_call_id, exactly
     * as an out-of-band delegate_to_helper refusal already is via
     * resolveAndValidate(). Every admitted assign_part call carries its
     * own managed_task_id/part_id so createDelegationRow() stamps them.
     *
     * @param array<int, array<string, mixed>> $toolCalls
     * @return array<string, array<string, mixed>>|null
     */
    private function resolveDelegateToHelperBatchResults(array $toolCalls, Conversation $conversation, ?string $runId = null, ?string $stepId = null, int $iteration = 1): ?array
    {
        $relevantCalls = array_values(array_filter(
            $toolCalls,
            fn (array $toolCall) => in_array($toolCall['function']['name'] ?? '', ['delegate_to_helper', 'assign_part'], true),
        ));

        if (count($relevantCalls) < 2) {
            return null;
        }

        $managedTask = $conversation->channel === 'managed-task'
            ? ManagedTask::where('conversation_id', $conversation->id)->first()
            : null;

        $results = [];
        $calls = [];
        $partIdByToolCallId = [];
        // The original tool calls that will be dispatched, kept alongside
        // $calls so the funnel's start half can classify and bound them.
        $dispatchedToolCalls = [];

        foreach ($relevantCalls as $toolCall) {
            $name = $toolCall['function']['name'] ?? '';
            $arguments = json_decode($toolCall['function']['arguments'] ?? '{}', true) ?: [];
            $toolCallId = $toolCall['id'] ?? '';

            if ($name === 'assign_part') {
                if ($managedTask === null) {
                    $results[$toolCallId] = ['error' => 'not_a_managed_task', 'message' => 'assign_part is only usable inside a managed task.'];
                    continue;
                }

                $part = ManagedTaskPart::where('managed_task_id', $managedTask->id)
                    ->where('id', $arguments['part_id'] ?? null)
                    ->first();

                if ($part === null) {
                    $results[$toolCallId] = ['error' => 'unknown_part', 'message' => 'The named part could not be found for this managed task.'];
                    continue;
                }

                $refusal = app(ManagerService::class)->admitAssignmentRound($managedTask, $part);
                if ($refusal !== null) {
                    $results[$toolCallId] = $refusal;
                    continue;
                }

                $partIdByToolCallId[$toolCallId] = $part->id;

                $calls[] = [
                    'tool_call_id' => $toolCallId,
                    'helper_agent_id' => $arguments['helper_agent_id'] ?? null,
                    'task' => $arguments['task'] ?? null,
                    'context' => $arguments['context'] ?? null,
                    'managed_task_id' => $managedTask->id,
                    'part_id' => $part->id,
                ];
                $dispatchedToolCalls[] = $toolCall;
            } else {
                $calls[] = [
                    'tool_call_id' => $toolCallId,
                    'helper_agent_id' => $arguments['helper_agent_id'] ?? null,
                    'task' => $arguments['task'] ?? null,
                    'context' => $arguments['context'] ?? null,
                ];
                $dispatchedToolCalls[] = $toolCall;
            }
        }

        if (!empty($calls)) {
            $stepRef = ($runId !== null && $stepId !== null)
                ? new StepRef($runId, $stepId, $iteration)
                : null;

            // The start half runs before the batch is entered: every member
            // is marked started (and the lease extended over the delegation
            // bound) before any delegation row is created, so a kill inside
            // the batch leaves every member coherently started.
            if ($stepRef !== null) {
                app(CheckpointedToolExecutor::class)->startBatch($stepRef, $dispatchedToolCalls, $conversation);
            }

            $batchResults = app(DelegationService::class)->delegateBatch($conversation, $calls);

            foreach ($batchResults as $toolCallId => $result) {
                $results[$toolCallId] = $result;

                if ($stepRef !== null) {
                    app(CheckpointedToolExecutor::class)->recordCompleted($stepRef, $toolCallId, $result);
                }

                if (isset($result['delegation_id'], $partIdByToolCallId[$toolCallId])) {
                    ManagedTaskPart::where('id', $partIdByToolCallId[$toolCallId])
                        ->update(['current_delegation_id' => $result['delegation_id']]);
                }
            }
        }

        return $results;
    }

    /**
     * Compose the user-facing disclosure sentence for a routing decision on
     * this conversation, and mark it disclosed in the same call
     * (102-router-pattern, US2, contracts §6). Returns null when there is
     * nothing to disclose — a conversation whose routing_reason is null
     * (never routed, or pre-feature), or whose routing decision has already
     * been disclosed on an earlier turn.
     *
     * Resolves the handling agent via Agent::withTrashed()->find() plus the
     * null-safe ?-> operator, mirroring composeHandoffDisclosure()'s own
     * posture — the agent may have since been soft-deleted, and this must
     * never throw and crash the entire turn's response.
     */
    public function composeRoutingDisclosure(Conversation $conversation): ?string
    {
        if ($conversation->routing_reason === null || $conversation->routing_disclosed_at !== null) {
            return null;
        }

        $agentName = Agent::withTrashed()->find($conversation->agent_id)?->name ?? 'a retired agent';

        $sentence = match ($conversation->routing_reason) {
            'automatic' => "This conversation is being handled by \"{$agentName}\", automatically matched to your request.",
            'default' => "This conversation is being handled by \"{$agentName}\", the default handler — no specialist was a clear match.",
            'explicit' => "This conversation is being handled by \"{$agentName}\", as you requested.",
            default => "This conversation is being handled by \"{$agentName}\".",
        };

        $conversation->update(['routing_disclosed_at' => now()]);

        return $sentence;
    }

    /**
     * Compose the user-facing disclosure sentence for any undisclosed
     * handoff(s) on this conversation, and mark them disclosed in the same
     * call (093-agent-handoff, US2, contracts §2, research.md D6). Returns
     * null when there is nothing to disclose — the ordinary case for a
     * conversation that has never been handed off, or whose most recent
     * handoff has already been disclosed.
     *
     * Resolves the receiving agent via Agent::withTrashed()->find() plus
     * the null-safe ?-> operator — never an unguarded Agent::find()->name
     * — because the receiving agent may have been soft-deleted between the
     * handoff succeeding and this disclosure firing on a later turn,
     * and an unguarded ->name access on a null lookup would throw and
     * crash the entire turn's response, not just the disclosure.
     * withTrashed() still surfaces a since-retired agent's real name
     * (FR-005 — a past handoff must remain plainly visible even after the
     * named agent is later retired; mirrors §3's own read-endpoint
     * behavior for the same case), so the generic "a retired agent"
     * fallback only fires when the row is genuinely unresolvable (no
     * matching Agent row at all, trashed or not), never merely because
     * the agent has since been deactivated or soft-deleted.
     */
    public function composeHandoffDisclosure(Conversation $conversation): ?string
    {
        $undisclosed = ConversationHandoff::where('conversation_id', $conversation->id)
            ->whereNull('disclosed_at')
            ->orderBy('position')
            ->get();

        if ($undisclosed->isEmpty()) {
            return null;
        }

        $latest = $undisclosed->last();
        $name = Agent::withTrashed()->find($latest->to_agent_id)?->name ?? 'a retired agent';
        $sentence = $latest->reason === 'unavailable'
            ? "The previous specialist became unavailable; this conversation has moved to \"{$name}\"."
            : "This conversation has been handed off to \"{$name}\".";

        ConversationHandoff::where('conversation_id', $conversation->id)
            ->whereNull('disclosed_at')
            ->update(['disclosed_at' => now()]);

        return $sentence;
    }

    /**
     * Compose the user-facing disclosure sentence for every delegation
     * made during this run (098-delegation-protocol, research.md D7).
     * Scoped by run, not by an ever-disclosed flag -- unlike handoff's
     * "only the most recent redirect matters" semantics, every delegation
     * this run made should be named, so each run composes its own
     * disclosure exactly once, from exactly the delegations that happened
     * during it.
     */
    public function composeDelegationDisclosure(?string $runId): ?string
    {
        if ($runId === null) {
            return null;
        }

        // 109-agent-as-capability (Phase 3/US1, FR-003, contracts/
        // capability-agent-call.md): a capability-offering-originated
        // Delegation row must NEVER be announced back to the calling
        // agent -- doing so would itself be exactly the "indication that a
        // capability entry is backed by another agent" FR-003 forbids.
        // Ordinary delegate_to_helper delegations are unaffected (every
        // pre-existing row defaults to this origin).
        $names = Delegation::where('parent_run_id', $runId)
            ->where('origin', 'delegate_to_helper')
            ->get()
            ->map(fn (Delegation $delegation) => Agent::withTrashed()->find($delegation->helper_agent_id)?->name ?? 'a retired agent')
            ->unique()
            ->values();

        if ($names->isEmpty()) {
            return null;
        }

        $quoted = $names->map(fn ($name) => "\"{$name}\"")->all();
        $last = array_pop($quoted);
        $joined = empty($quoted) ? $last : implode(', ', $quoted).' and '.$last;

        return "This response included work delegated to {$joined}.";
    }

    /**
     * Condense a tool result if it exceeds the configured token threshold.
     * Returns an array with 'content' and optional metadata fields.
     */
    private function condenseToolResult(string $result, string $conversationId, string $toolName = 'unknown'): array
    {
        if (!$this->toolResultCondenser || !config('llm-client.tool_result_condensation.enabled', false)) {
            return ['content' => $result];
        }

        $condensed = $this->toolResultCondenser->condense($conversationId, $toolName, $result);

        return [
            'content' => $condensed['content'],
            'reference_id' => $condensed['reference_id'] ?? null,
            'original_tokens' => $condensed['original_tokens'] ?? null,
            'condensed_tokens' => $condensed['condensed_tokens'] ?? null,
            'method' => $condensed['method'] ?? null,
            'condensed' => $condensed['condensed'] ?? false,
        ];
    }
}
