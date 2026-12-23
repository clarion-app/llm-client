<?php

namespace ClarionApp\LlmClient;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\Backend\Events\InstallComposerPackageEvent;
use ClarionApp\Backend\Events\UninstallComposerPackageEvent;
use ClarionApp\LlmClient\Commands\EmbedMemoryCommand;
use ClarionApp\LlmClient\Commands\ReindexOperationsCommand;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Listeners\ReindexOnPackageChange;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Providers\AnthropicProvider;
use ClarionApp\LlmClient\Providers\LlamaCppProvider;
use ClarionApp\LlmClient\Providers\OpenAiProvider;
use ClarionApp\LlmClient\Providers\ProviderRegistry;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\ContextWindowBudgeter;
use ClarionApp\LlmClient\Services\ConversationCondenser;
use ClarionApp\LlmClient\Services\McpToolRegistry;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\LlmClient\Services\McpPromptRegistry;
use ClarionApp\LlmClient\Services\McpResourceHandler;
use ClarionApp\LlmClient\Services\MessageFormatter;
use ClarionApp\LlmClient\Services\OperationCache;
use ClarionApp\LlmClient\Services\OperationsSearchService;
use ClarionApp\LlmClient\Services\StructuredOutputPresetRegistry;
use ClarionApp\LlmClient\Services\SchemaMerger;
use ClarionApp\LlmClient\Services\ToolFormatter;
use ClarionApp\LlmClient\Services\MemoryService;
use ClarionApp\LlmClient\Services\MemoryEvictionService;
use ClarionApp\LlmClient\Services\EmbeddingService;
use ClarionApp\LlmClient\Services\EndpointResolver;
use ClarionApp\LlmClient\Services\RoleResolver;
use ClarionApp\LlmClient\Services\DeclarativeMemoryService as DeclarativeMemoryServiceImpl;
use ClarionApp\LlmClient\Services\EpisodicMemoryService;
use ClarionApp\LlmClient\Services\EpisodicMemorySearchService;
use ClarionApp\LlmClient\Contracts\DeclarativeMemoryService as DeclarativeMemoryServiceContract;
use ClarionApp\LlmClient\Contracts\FeedbackSignalAccumulator as FeedbackSignalAccumulatorContract;
use ClarionApp\LlmClient\Contracts\MemoryService as MemoryServiceContract;
use ClarionApp\LlmClient\Contracts\EpisodicMemoryService as EpisodicMemoryServiceContract;
use ClarionApp\LlmClient\Services\FeedbackSignalAccumulator as FeedbackSignalAccumulatorImpl;
use ClarionApp\LlmClient\Events\AgentTurnCompleted;
use ClarionApp\LlmClient\Events\ConversationEnded;
use ClarionApp\LlmClient\Events\EpisodicMemoryGenerationFailed;
use ClarionApp\LlmClient\Events\FeedbackReceived;
use ClarionApp\LlmClient\Listeners\CleanupScratchMemory;
use ClarionApp\LlmClient\Listeners\CleanupShortTermMemory;
use ClarionApp\LlmClient\Listeners\PersistFeedbackSignal;
use ClarionApp\LlmClient\Presets\DecisionPreset;
use ClarionApp\LlmClient\Presets\SummaryPreset;
use ClarionApp\LlmClient\Presets\ExtractionPreset;
use ClarionApp\LlmClient\Presets\DelegationResultPreset;
use GuzzleHttp\Client;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;

class LlmClientServiceProvider extends ClarionPackageServiceProvider
{
    /**
     * How long the overlap mutex of a recovery sweep lasts. A scheduler
     * process killed while a sweep runs never releases it, and the
     * framework's default (a day) would then skip the sweep on every tick
     * for a day. A sweep takes seconds, so a minute is ample for a live one and
     * lets a dead one's mutex lapse by the scheduler's next tick or two.
     */
    private const SWEEP_MUTEX_MINUTES = 1;

    public function boot(): void
    {
        parent::boot();

        // The run checkpoint writes to the run's own row, which the run
        // trace mints. With run tracing disabled there is no run row, so a
        // run that resume is enabled to resume has nowhere to be written —
        // the feature is silently inert. Say so once at boot.
        if (!config('llm-client.run_trace.enabled', true) && config('llm-client.resume.enabled', true)) {
            \Illuminate\Support\Facades\Log::warning('llm-client: resume is enabled but run tracing is disabled; runs cannot be checkpointed and will not be resumable.');
        }

        // A silence threshold at or beyond the detection window could never
        // fire before resume detection acts on the same run. A
        // misconfiguration must never stop boot.
        try {
            $silence = (int) config('llm-client.progress.silence_threshold_seconds', 180);
            $window = (int) config('llm-client.resume.detection_window_seconds', 300);
            if ($silence >= $window) {
                \Illuminate\Support\Facades\Log::warning('llm-client: progress.silence_threshold_seconds ('.$silence.') is not below resume.detection_window_seconds ('.$window.'); a silent task will be treated as interrupted before it is reported as silent.');
            }
        } catch (\Throwable) {
            // Logging or config trouble is not a reason to refuse to boot.
        }

        $this->loadMigrationsFrom(__DIR__.'/Migrations');

        $this->app->booted(function () {
            if(!$this->app->routesAreCached())
            {
                require __DIR__.'/Routes.php';
            }
        });

        // Register event listeners for package install/uninstall
        Event::listen(
            [InstallComposerPackageEvent::class, UninstallComposerPackageEvent::class],
            ReindexOnPackageChange::class
        );

        // Register memory lifecycle event listeners
        Event::listen(AgentTurnCompleted::class, CleanupScratchMemory::class);
        Event::listen(ConversationEnded::class, CleanupShortTermMemory::class);

        // Register episodic memory event listener (dispatch job on conversation end)
        Event::listen(ConversationEnded::class, function ($event) {
            $job = new \ClarionApp\LlmClient\Jobs\GenerateEpisodicMemoryJob(
                $event->conversation_id,
                $event->agent_id
            );
            dispatch($job);
        });

        // Register feedback signal persistence listener
        Event::listen(FeedbackReceived::class, PersistFeedbackSignal::class);

        // Register broadcast channel for episodic memory failure notifications
        \Illuminate\Support\Facades\Broadcast::channel('user.{userId}.episodic-memory-failed', function ($user, $userId) {
            return (string) $user->id === (string) $userId;
        });

        // Register broadcast channel for preference proposal notifications
        \Illuminate\Support\Facades\Broadcast::channel('user.{userId}.preference-proposal', function ($user, $userId) {
            return (string) $user->id === (string) $userId;
        });

        // Register Conversation observer for operation cache cleanup
        \ClarionApp\LlmClient\Models\Conversation::observe(
            \ClarionApp\LlmClient\Observers\ConversationObserver::class
        );

        // Register Artisan commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                ReindexOperationsCommand::class,
                EmbedMemoryCommand::class,
                \ClarionApp\LlmClient\Commands\CleanupExpiredEpisodicMemoriesCommand::class,
                \ClarionApp\LlmClient\Commands\EndIdleConversationsCommand::class,
                \ClarionApp\LlmClient\Commands\PurgeExpiredContextManagementMetricsCommand::class,
                \ClarionApp\LlmClient\Commands\ResolveAbandonedRunsCommand::class,
                \ClarionApp\LlmClient\Commands\ResumeInterruptedRunsCommand::class,
                \ClarionApp\LlmClient\Commands\EmitRunProgressCommand::class,
                \ClarionApp\LlmClient\Commands\ResolveExpiredQuestionsCommand::class,
                \ClarionApp\LlmClient\Commands\ReleaseAbandonedReservationsCommand::class,
                \ClarionApp\LlmClient\Commands\PurgeExpiredRunTracesCommand::class,
                \ClarionApp\LlmClient\Commands\ForwardRunTracesCommand::class,
                \ClarionApp\LlmClient\Commands\MigrateUserSettingsCommand::class,
                \ClarionApp\LlmClient\Commands\ResolveStalledEvalRunsCommand::class,
                \ClarionApp\LlmClient\Commands\ResolveStalledDelegationsCommand::class,
                \ClarionApp\LlmClient\Commands\ResolveStalledManagedTasksCommand::class,
                \ClarionApp\LlmClient\Commands\ResolveStalledSequenceRunsCommand::class,
                \ClarionApp\LlmClient\Commands\RecomputeEvalPassRateSummariesCommand::class,
                \ClarionApp\LlmClient\Commands\AgentCreateCommand::class,
                \ClarionApp\LlmClient\Commands\AgentKindsCommand::class,
                \ClarionApp\LlmClient\Commands\EvaluateSchedulerTriggersCommand::class,
                \ClarionApp\LlmClient\Commands\RefreshStaleMcpClientServersCommand::class,
                \ClarionApp\LlmClient\Commands\PurgeMcpClientConnectionTestsCommand::class,
                \ClarionApp\LlmClient\Commands\PurgeExpiredWorkspaceChangesCommand::class,
                \ClarionApp\LlmClient\Commands\ReindexProjectCommandsCommand::class,
            ]);
        }

        // Named rate limiter bounding how many eval-run case executions
        // may be admitted to run per minute, installation-wide
        // (research.md D9) — attached to every RunEvalCaseJob via its own
        // middleware(). Independent of BudgetGate (money); this is a
        // throughput/saturation concern, not a spend one.
        RateLimiter::for('eval-run-cases', function () {
            // Null-coalesced rather than relying solely on config()'s own
            // default argument: Illuminate\Config\Repository::offsetUnset()
            // sets a key's value to null rather than removing it, so an
            // explicitly-null config value must fall back to the
            // documented default the same way a genuinely absent key
            // does — otherwise (int) null silently becomes 0, disabling
            // eval-run case throughput entirely.
            return Limit::perMinute((int) (config('llm-client.eval_runs.max_cases_per_minute') ?? 30));
        });

        // Nothing else ends a conversation session, so this sweep is what makes
        // short-term memory cleanup and episodic capture happen at all. Registered
        // here rather than left to the host app, because forgetting it does not
        // fail loudly — memories simply never get captured.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('llm-client:end-idle-conversations')
                ->everyFiveMinutes()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Purge expired context management metrics daily.
            // User summaries are lifetime rollups and are always exempted.
            $schedule->command('llm-client:purge-context-metrics')
                ->daily()
                ->withoutOverlapping();

            // Resolve abandoned (stale in_progress) agent runs every five minutes.
            $schedule->command('llm-client:resolve-abandoned-runs')
                ->everyFiveMinutes()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Detect interrupted (lease-expired) agent runs every minute and
            // resume them in their own run, from their newest checkpoint.
            $schedule->command('llm-client:resume-interrupted-runs')
                ->everyMinute()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Show task progress on messaging channels: a first message that
            // is due, a status message due by its interval, the closing
            // update of a task that ended, and repair of a lost nudge.
            $schedule->command('llm-client:emit-run-progress')
                ->everyMinute()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Re-drive agent questions that were resolved but whose run never
            // resumed (the resolving process died first) every minute, so a
            // paused task waits at most a minute past the grace window.
            $schedule->command('llm-client:resolve-expired-questions')
                ->everyMinute()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Release cost reservations left held by a process that never
            // resolved them itself -- a crashed worker (US2, research.md
            // D6) -- every five minutes.
            $schedule->command('llm-client:release-abandoned-reservations')
                ->everyFiveMinutes()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Resolve stalled (stale in_progress) eval runs every five
            // minutes — the automatic half of research.md D8's
            // resumption mechanism, so an operator does not have to
            // notice and manually resume every interrupted run.
            $schedule->command('llm-client:resolve-stalled-eval-runs')
                ->everyFiveMinutes()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Force-finalize stalled concurrent delegation batch members,
            // and (110-delegation-deadlock-timeout, US2/US3, research.md
            // D3) stalled solo (non-batch) delegations whose owning
            // process died mid-chain, every five minutes
            // (101-parallel-subagent-execution, US3, research.md D4 layer
            // 3) — the crash-recovery backstop for the case
            // delegateBatch()'s own join-wait deadline cannot cover: the
            // parent's own process dying before that check ever runs.
            $schedule->command('llm-client:resolve-stalled-delegations')
                ->everyFiveMinutes()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Restart-survival sweep for managed tasks (103-manager-agent,
            // US4, research.md D7): resumes a task whose worker died
            // mid-task by re-dispatching a fresh RunManagedTaskStepJob, or
            // force-finalizes it with a shortfall once its own wall-clock
            // bound has already passed -- so a stalled task is never
            // resumed forever.
            $schedule->command('llm-client:resolve-stalled-managed-tasks')
                ->everyFiveMinutes()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Crash-recovery sweep for sequence pipeline runs
            // (105-stage-pipeline, US4, research.md D6): re-dispatches a
            // fresh RunSequenceStageJob for a stale run blocked on a
            // safely-repeatable (idempotent) stage, or force-fails a run
            // blocked on a non-idempotent one -- the automatic counterpart
            // to SequenceController::resume(), sharing the identical
            // SequenceService::resumeSafety() idempotency check.
            $schedule->command('llm-client:resolve-stalled-sequence-runs')
                ->everyFiveMinutes()
                ->withoutOverlapping(self::SWEEP_MUTEX_MINUTES);

            // Purge expired agent run traces daily.
            $schedule->command('llm-client:purge-run-traces')
                ->daily()
                ->withoutOverlapping();

            // Purge expired coding workspace change records daily
            // (122-workspace-browser-ui, US3, research.md D2) --
            // scheduled alongside the run-trace purge above but
            // structurally independent of it: its own config key
            // (coding_agent.change_record_retention_days), its own
            // command class, its own table.
            $schedule->command('llm-client:purge-workspace-changes')
                ->daily()
                ->withoutOverlapping();

            // Drain the external-forwarding buffer every minute. A tick with
            // nothing due (forwarding disabled, or nothing queued) is a no-op.
            $schedule->command('llm-client:forward-run-traces')
                ->everyMinute()
                ->withoutOverlapping();

            // Tick every active scheduler trigger every minute and dispatch
            // RunSchedulerTriggerJob for whichever ones a due evaluation
            // newly wins the scheduler_trigger_firings dedup latch for. No
            // separate crash-recovery sweep is registered for this one --
            // the existing resolve-abandoned-runs sweep above already
            // force-closes a stale in_progress run left behind by a crashed
            // RunSchedulerTriggerJob, whatever kind of agent_runs row
            // produced it.
            $schedule->command('llm-client:evaluate-scheduler-triggers')
                ->everyMinute()
                ->withoutOverlapping();

            // Refresh any configured MCP client server whose cached tool
            // list is stale or missing -- the out-of-band sweep that keeps
            // search_operations' external-tool results current across
            // sessions without a live call on the search path itself.
            $schedule->command('llm-client:refresh-external-mcp-tools')
                ->everyFiveMinutes()
                ->withoutOverlapping();

            // Purge expired MCP client connection-test rows hourly --
            // tighter than the run-trace purge's own ->daily(), since
            // this table's rows are credential-bearing scratch state with
            // a much shorter default retention (1 hour) than a durable
            // audit trail should be allowed to linger.
            $schedule->command('llm-client:purge-mcp-connection-tests')
                ->hourly()
                ->withoutOverlapping();

            // Rebuild the project-command slice of the operations search
            // index every five minutes (128-project-command-indexing,
            // US3, research.md D3) -- the sole mechanism that makes a
            // workspace's added/edited/removed command templates, and a
            // workspace's own removal, show up (or disappear) in
            // search_operations within a bounded window with zero manual
            // reindex/reinstall/restart action, exactly mirroring
            // llm-client:resolve-abandoned-runs above (its own cited
            // precedent, spec.md's Assumptions section): a synchronous,
            // self-contained sweep on the same cadence and idiom, not a
            // dispatched queued job whose timeliness would depend on a
            // worker being alive.
            $schedule->command('llm-client:reindex-project-commands')
                ->everyFiveMinutes()
                ->withoutOverlapping();
        });

        // Populate provider registry with factory callables
        $this->registerProviders();

        // Register built-in structured output presets
        $this->registerPresets();

        // Register built-in ready-made agent kinds (089-agent-scaffolding-cli)
        $this->registerAgentKinds();

        // Register built-in ready-made agent starting points
        $this->registerAgentStartingPoints();
    }

    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(
            __DIR__.'/../config/llm-client.php', 'llm-client'
        );

        $this->app->singleton(OperationCache::class, function ($app) {
            // Resolve the store named in config; null falls back to the
            // application default. Passing $app['cache.store'] here instead
            // would silently ignore operation_cache.store and can leave the
            // cache on a per-worker store, reproducing the process-local bug.
            $storeName = $app['config']->get('llm-client.operation_cache.store');

            return new OperationCache(null, $app['cache']->store($storeName));
        });

        $this->app->singleton(ProviderRegistry::class, function () {
            return new ProviderRegistry();
        });

        // Bound here rather than in boot() so another package's boot() can
        // register its own channel adapter regardless of provider order.
        $this->app->singleton(\ClarionApp\LlmClient\Services\ConversationChannelRegistry::class, function ($app) {
            $registry = new \ClarionApp\LlmClient\Services\ConversationChannelRegistry();
            $registry->register($app->make(\ClarionApp\LlmClient\Services\WebChannelDelivery::class));

            return $registry;
        });

        // How another package (e.g. a messaging channel) applies an answer
        // given through its own controls; bound in register() so it can be
        // resolved from any provider's boot().
        $this->app->bind(
            \ClarionApp\LlmClient\Contracts\InteractiveQuestionAnswers::class,
            \ClarionApp\LlmClient\Services\InteractiveAnswerService::class,
        );

        // One single-turn model request for another package; stateless.
        $this->app->bind(
            \ClarionApp\LlmClient\Contracts\OneShotModelRequests::class,
            \ClarionApp\LlmClient\Services\OneShotModelRequestService::class,
        );

        $this->app->singleton(ToolFormatter::class, function ($app) {
            return new ToolFormatter();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\ChunkPartitioner::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\ChunkPartitioner();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\CondensationSummaryStore::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\CondensationSummaryStore($app['cache.store']);
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\MessageScorer::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\MessageScorer();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\CoherenceValidator::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\CoherenceValidator();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\SmartHistoryTrimmer::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\SmartHistoryTrimmer(
                $app->make(\ClarionApp\LlmClient\Services\MessageScorer::class),
                $app->make(\ClarionApp\LlmClient\Services\CoherenceValidator::class)
            );
        });

        $this->app->singleton(ConversationCondenser::class, function ($app) {
            return new ConversationCondenser(
                $app->make(\ClarionApp\LlmClient\Services\ChunkPartitioner::class),
                $app->make(\ClarionApp\LlmClient\Services\CondensationSummaryStore::class),
                $app->make(ContextWindowBudgeter::class),
                $app->make(\ClarionApp\LlmClient\Presets\CondensationPreset::class),
                $app->make(\ClarionApp\LlmClient\Services\SmartHistoryTrimmer::class),
                null,
                $app->make(ProviderRegistry::class)
            );
        });

        $this->app->singleton(ContextWindowBudgeter::class, function ($app) {
            return new ContextWindowBudgeter();
        });

        $this->app->singleton(AgentLoopService::class, function ($app) {
            return new AgentLoopService(
                $app->make(McpToolRegistry::class),
                $app->make(McpToolExecutor::class),
                $app->make(OperationCache::class),
                $app->make(ProviderRegistry::class),
                $app->make(MessageFormatter::class),
                $app->make(ToolFormatter::class),
                null,
                $app->make(StructuredOutputPresetRegistry::class),
                $app->make(MemoryServiceContract::class),
                null,
                null,
                $app->make(ContextWindowBudgeter::class),
                $app->make(ConversationCondenser::class),
                null,
                null,
                $app->make(\ClarionApp\LlmClient\Services\AutoMemoryRetriever::class),
                $app->make(\ClarionApp\LlmClient\Services\MetricsRecorder::class),
                $app->make(\ClarionApp\LlmClient\Services\RunTraceRecorder::class),
                null,
                $app->make(\ClarionApp\LlmClient\Services\EffectiveBoundResolver::class),
                $app->make(\ClarionApp\LlmClient\Services\TaskWorkspaceQuery::class)
            );
        });

        // The two classes below take optional collaborators (nullable, null
        // by default). Laravel 11 built such a parameter from the container
        // whenever it could; later framework lines pass null unless the
        // parameter's class is bound, so a handler built by the container
        // would quietly record no usage and condense nothing. These bindings
        // build each class the way Laravel 11 autowiring did, on every line:
        // a new instance per resolution (not a singleton), every resolvable
        // collaborator resolved, an unbound interface left null.
        $this->app->bind(\ClarionApp\LlmClient\Services\ToolResultCondenser::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\ToolResultCondenser(
                $app->make(\ClarionApp\LlmClient\Services\StructureReducer::class),
                $app->bound(\ClarionApp\LlmClient\Contracts\LlmProvider::class)
                    ? $app->make(\ClarionApp\LlmClient\Contracts\LlmProvider::class)
                    : null,
                $app->make(ProviderRegistry::class),
            );
        });

        $this->app->bind(\ClarionApp\LlmClient\AgentLoopStreamHandler::class, function ($app) {
            return new \ClarionApp\LlmClient\AgentLoopStreamHandler(
                $app->make(\ClarionApp\LlmClient\Services\ToolResultCondenser::class),
                $app->make(\ClarionApp\LlmClient\Services\MetricsRecorder::class),
                $app->make(\ClarionApp\LlmClient\Services\RunTraceRecorder::class),
            );
        });

        $this->app->singleton(McpPromptRegistry::class, function ($app) {
            return new McpPromptRegistry();
        });

        $this->app->singleton(McpResourceHandler::class, function ($app) {
            return new McpResourceHandler();
        });

        $this->app->singleton(OperationsSearchService::class, function ($app) {
            return new OperationsSearchService();
        });

        $this->app->singleton(SchemaMerger::class, function () {
            return new SchemaMerger();
        });

        $this->app->singleton(StructuredOutputPresetRegistry::class, function ($app) {
            return new StructuredOutputPresetRegistry($app->make(SchemaMerger::class));
        });

        // Register memory services as singletons
        $this->app->singleton(MemoryEvictionService::class, function () {
            return new MemoryEvictionService();
        });

        $this->app->singleton(EmbeddingService::class, function ($app) {
            return new EmbeddingService(
                $app->make(ProviderRegistry::class),
                $app->make(RoleResolver::class)
            );
        });

        $this->app->singleton(MemoryServiceContract::class, function ($app) {
            return new MemoryService(
                $app->make(MemoryEvictionService::class),
                $app->make(EmbeddingService::class)
            );
        });

        // Register episodic memory services as singletons
        $this->app->singleton(EpisodicMemoryServiceContract::class, function ($app) {
            return new EpisodicMemoryService();
        });

        $this->app->singleton(EpisodicMemorySearchService::class, function ($app) {
            return new EpisodicMemorySearchService(
                $app->make(EmbeddingService::class)
            );
        });

        // Register declarative memory service
        $this->app->singleton(DeclarativeMemoryServiceContract::class, function ($app) {
            return new DeclarativeMemoryServiceImpl(
                $app->make(EmbeddingService::class)
            );
        });

        // Register feedback signal accumulator
        $this->app->singleton(FeedbackSignalAccumulatorContract::class, function () {
            return new FeedbackSignalAccumulatorImpl();
        });

        // Register auto memory retriever
        $this->app->singleton(\ClarionApp\LlmClient\Services\AutoMemoryRetriever::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AutoMemoryRetriever(
                $app->make(DeclarativeMemoryServiceContract::class),
                $app->make(EpisodicMemorySearchService::class),
                $app->make(MemoryServiceContract::class),
                $app->make(EmbeddingService::class),
                $app->make(\ClarionApp\LlmClient\Services\PreferenceInjector::class),
                $app->make(\ClarionApp\LlmClient\Services\MetricsRecorder::class)
            );
        });

        // Register run trace services
        $this->app->singleton(\ClarionApp\LlmClient\Services\RunTraceRecorder::class, function () {
            return new \ClarionApp\LlmClient\Services\RunTraceRecorder();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\RunTraceQuery::class, function () {
            return new \ClarionApp\LlmClient\Services\RunTraceQuery();
        });

        // Fault-injection seam (spec 134, research D21): production binds
        // the no-op (one method call per named point); tests swap in
        // SnapshotFaultInjector to stage a dead worker.
        $this->app->singleton(\ClarionApp\LlmClient\Contracts\FaultInjector::class, function () {
            return new \ClarionApp\LlmClient\Services\NullFaultInjector();
        });

        // The execution lease (spec 134, lease contract §1): one per
        // process — the nonce is per process, shared by every instance, so
        // a singleton keeps every write in this process under one nonce.
        $this->app->singleton(\ClarionApp\LlmClient\Services\RunLease::class);
        $this->app->singleton(\ClarionApp\LlmClient\Services\ActionLiveness::class);
        // The nudge keeps a per-process memo of which runs report progress.
        // The emitter is resolved afresh on purpose: it counts its own
        // channel calls.
        $this->app->singleton(\ClarionApp\LlmClient\Services\RunProgressNudge::class);
        $this->app->singleton(\ClarionApp\LlmClient\Services\ProgressEligibility::class);
        $this->app->singleton(\ClarionApp\LlmClient\Services\ProgressEmissionPolicy::class);
        $this->app->singleton(\ClarionApp\LlmClient\Services\TaskProgressText::class);
        // On-demand status and the Refresh control: stateless, resolved on demand.
        $this->app->bind(\ClarionApp\LlmClient\Contracts\ProgressStatusRequests::class, \ClarionApp\LlmClient\Services\ProgressStatusRequests::class);

        // The strict checkpoint writer (spec 134, checkpoint-ledger
        // contract §1): scoped, depends on the lease.
        $this->app->scoped(\ClarionApp\LlmClient\Services\RunCheckpoint::class);

        // Who is finishing a multi-opinion request: scoped so a queue worker
        // gets a new holder name for each job, and a finisher keeps its own
        // for the whole of one.
        $this->app->scoped(\ClarionApp\LlmClient\Services\ConsensusFinishLease::class);

        // The effect classifier and the liveness bound: stateless, resolved
        // on demand.
        $this->app->singleton(\ClarionApp\LlmClient\Services\ToolEffectClassifier::class);
        $this->app->singleton(\ClarionApp\LlmClient\Services\ToolLivenessBound::class);

        // The tool funnel: brackets every tool execution with the start and
        // completion markers; stateless, depends on the checkpoint writer.
        $this->app->singleton(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class);

        // The resume: the planner, the resumer, cancellation, the event log,
        // the user-facing words, and the paused-run exemptions both sweeps
        // share. All stateless.
        $this->app->bind(\ClarionApp\LlmClient\Services\ResumePlanner::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\RunResumer::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\RunCancellation::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\ProviderRetryScheduler::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\TaskNoticePoster::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\ResumeEventLog::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\TaskResumeText::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\PausedRunQuery::class);

        // Register role resolution services
        $this->app->singleton(\ClarionApp\LlmClient\Services\RoleResolver::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\RoleResolver(
                $app->make(ProviderRegistry::class)
            );
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\RoleAssignmentService::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\RoleAssignmentService(
                $app->make(\ClarionApp\LlmClient\Services\RoleResolver::class)
            );
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\RoleTestRunner::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\RoleTestRunner(
                $app->make(\ClarionApp\LlmClient\Services\RoleResolver::class),
                $app->make(ProviderRegistry::class)
            );
        });

        // Register endpoint resolver
        $this->app->singleton(EndpointResolver::class, function () {
            return new EndpointResolver();
        });

        // Register content sanitizer for action content redaction and truncation
        $this->app->singleton(\ClarionApp\LlmClient\Services\ContentSanitizer::class, function () {
            return new \ClarionApp\LlmClient\Services\ContentSanitizer();
        });

        // scoped(), deliberately — and NOT singleton() like every other
        // binding in this method. BudgetLedger memoizes the consumption
        // figure it reads, so that the two scope reads and any repeated
        // checks within one request or job share one read and the memo is
        // then discarded. In a web request scoped() and singleton() are
        // indistinguishable, but a queue worker keeps one container alive
        // across many jobs and flushes only *scoped* instances between
        // them: a singleton ledger would carry the first job's consumption
        // figure into every later job for the life of the worker, letting
        // work through long after a ceiling had been crossed. That is a
        // binding mistake a passing single-process test suite would never
        // reveal, which is why it is written down here.
        $this->app->scoped(\ClarionApp\LlmClient\Services\BudgetLedger::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\BudgetLedger(
                $app->make(\ClarionApp\LlmClient\Services\CostRollupQuery::class)
            );
        });

        // Stateless — it holds no memo and reads every ceiling row live, so
        // an operator's change takes effect on the next enforcement
        // decision with no restart. singleton() is safe here for exactly
        // the reason it is not safe for BudgetLedger above.
        $this->app->singleton(\ClarionApp\LlmClient\Services\SpendingCeilingService::class, function () {
            return new \ClarionApp\LlmClient\Services\SpendingCeilingService();
        });

        // Task budgets. The gate is scoped() for the same reason as
        // BudgetLedger: a queue worker must never carry one job's view of a
        // task into the next. It holds no memo today — every decision reads
        // the task row and its spend afresh, and the step claim is a single
        // conditional UPDATE — so scoping is a guard against one being
        // added, not a cache lifetime. The rest are stateless and resolved
        // fresh on every use, so a rebound CostRollupQuery or a config
        // change is seen immediately.
        $this->app->scoped(\ClarionApp\LlmClient\Services\TaskBudgetGate::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\TaskBudgetService::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\TaskBudgetLimits::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\TaskBudgetText::class);
        $this->app->bind(\ClarionApp\LlmClient\Services\UserReachability::class);

        // scoped(), for the same reason BudgetLedger is — and for one more of
        // its own. The gate keeps two pieces of per-unit-of-work state: the
        // ledger memo it reads through, and its own record of which scopes it
        // has already admitted. The second is what stops nested work inside a
        // live turn being re-evaluated and throwing mid-flight; as a singleton
        // it would instead become a standing pass for the life of a queue
        // worker, admitting every later job on the strength of the first one's
        // decision.
        $this->app->scoped(\ClarionApp\LlmClient\Services\BudgetGate::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\BudgetGate(
                $app->make(\ClarionApp\LlmClient\Services\SpendingCeilingService::class),
                $app->make(\ClarionApp\LlmClient\Services\BudgetLedger::class),
                $app->make(\ClarionApp\LlmClient\Services\CostEstimator::class),
                $app->make(\ClarionApp\LlmClient\Services\ReservationLedger::class),
            );
        });

        // Stateless — no memo, no per-instance admitted-once state. It
        // reads the conversation's already-persisted message history and
        // the live model_prices table fresh on every call, so an operator's
        // price change takes effect on the next estimate with no restart.
        // singleton() is safe here for the same reason it is for
        // SpendingCeilingService above.
        $this->app->singleton(\ClarionApp\LlmClient\Services\CostEstimator::class, function () {
            return new \ClarionApp\LlmClient\Services\CostEstimator();
        });

        // Stateless — like BudgetLedger it reads through to durable storage
        // on every call, but unlike BudgetLedger it keeps no per-instance
        // memo to become stale across a queue worker's jobs: every read and
        // write goes straight to budget_reservation_ledger/cost_reservations,
        // so singleton() carries none of BudgetLedger's cross-job staleness
        // risk.
        $this->app->singleton(\ClarionApp\LlmClient\Services\ReservationLedger::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\ReservationLedger(
                $app->make(\ClarionApp\LlmClient\Services\SpendingCeilingService::class),
            );
        });

        // Stateless — it holds no memo and reads every rate_limits row
        // live, so an operator's change takes effect on the next admission
        // decision with no restart. singleton() is safe here for the same
        // reason it is safe for SpendingCeilingService above.
        $this->app->singleton(\ClarionApp\LlmClient\Services\RateLimitService::class, function () {
            return new \ClarionApp\LlmClient\Services\RateLimitService();
        });

        // Stateless — it holds no per-instance property at all and reads
        // and writes an external Cache-backed key on every call, so one
        // shared instance is safe for the life of the process. singleton()
        // here, unlike RateLimitGate just below.
        $this->app->singleton(\ClarionApp\LlmClient\Services\RateLimitCounter::class, function () {
            return new \ClarionApp\LlmClient\Services\RateLimitCounter();
        });

        // scoped(), deliberately — and NOT singleton(), mirroring
        // BudgetGate above. RateLimitGate keeps its own per-instance record
        // of which users it has already admitted this request or job, and a
        // singleton would carry job n's admitted-once memo into every later
        // job for the life of a queue worker, silently exempting every
        // later job's user from rate limiting.
        $this->app->scoped(\ClarionApp\LlmClient\Services\RateLimitGate::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\RateLimitGate(
                $app->make(\ClarionApp\LlmClient\Services\RateLimitService::class),
                $app->make(\ClarionApp\LlmClient\Services\RateLimitCounter::class),
            );
        });

        // All three conversation-work-ceiling services are singleton(),
        // deliberately diverging from RateLimitGate/RateLimitCounter's own
        // scoped()/singleton() split above. Every one of them is stateless:
        // ConversationWorkCeilingService and ConversationWorkCounter hold no
        // per-instance property at all (the same reason RateLimitCounter is
        // already singleton()), and ConversationWorkGate carries no
        // per-instance "already evaluated" memo the way RateLimitGate does —
        // every one of its four in-loop call sites is a genuinely distinct
        // unit of work that must be counted, not the same unit of work
        // reachable two ways in one request, so there is no admitted-once
        // state a request or job boundary ever needs to reset.
        $this->app->singleton(\ClarionApp\LlmClient\Services\ConversationWorkCeilingService::class, function () {
            return new \ClarionApp\LlmClient\Services\ConversationWorkCeilingService();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\ConversationWorkCounter::class, function () {
            return new \ClarionApp\LlmClient\Services\ConversationWorkCounter();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\ConversationWorkGate::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\ConversationWorkGate(
                $app->make(\ClarionApp\LlmClient\Services\ConversationWorkCeilingService::class),
                $app->make(\ClarionApp\LlmClient\Services\ConversationWorkCounter::class),
            );
        });

        // scoped(), matching BudgetGate/RateLimitGate above — NOT
        // singleton() like ConversationWorkGate just above, and for the
        // same reason BudgetGate/RateLimitGate are scoped(): linkRun()
        // needs a same-request instance property to read back the
        // decision evaluate() just computed a few lines earlier in the
        // same request/job (research.md D3, corrected), the identical
        // shape BudgetGate::linkRun() already relies on for its own
        // $this->reservationIds.
        $this->app->scoped(\ClarionApp\LlmClient\Services\DegradationGate::class, function () {
            return new \ClarionApp\LlmClient\Services\DegradationGate();
        });

        // singleton(), unlike DegradationGate just above — this is a
        // stateless CRUD write path with no per-instance memo of any kind
        // (the identical reasoning ConversationWorkCeilingService/
        // RateLimitService are already singleton() for): every method
        // reads or writes the live reduction_steps table directly, so one
        // shared instance is safe for the life of the process, and an
        // operator's change is visible to the very next
        // DegradationGate::evaluate() call with no restart (FR-011/SC-008).
        $this->app->singleton(\ClarionApp\LlmClient\Services\ReductionLadderService::class, function () {
            return new \ClarionApp\LlmClient\Services\ReductionLadderService();
        });

        // bind(), not singleton() and not scoped(). The notifier holds no
        // state of its own, but it reads through BudgetLedger, whose memo is
        // deliberately per-request/per-job: a longer-lived notifier would
        // pin one job's ledger instance and compare every later job's
        // consumption against a figure that stopped being current when that
        // first job ended. Resolving a fresh one each time costs nothing and
        // always picks up the current scoped ledger.
        $this->app->bind(\ClarionApp\LlmClient\Services\BudgetThresholdNotifier::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\BudgetThresholdNotifier(
                $app->make(\ClarionApp\LlmClient\Services\SpendingCeilingService::class),
                $app->make(\ClarionApp\LlmClient\Services\BudgetLedger::class),
            );
        });

        // singleton() is safe here: AgentDefinitionParser::parse() holds no
        // state across calls — every config/catalog/model lookup it makes
        // is read fresh on each call (086-agent-yaml-schema).
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentDefinitionParser::class, function () {
            return new \ClarionApp\LlmClient\Services\AgentDefinitionParser();
        });

        // Both safe as singleton(): AgentQuery holds no state at all, and
        // AgentService holds only the already-singleton AgentDefinitionParser
        // — neither accumulates any per-request state across calls
        // (087-agent-model-versioning, Phase 3/US1).
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentQuery::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AgentQuery(
                $app->make(\ClarionApp\LlmClient\Services\AgentDefinitionParser::class),
            );
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentService::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AgentService(
                $app->make(\ClarionApp\LlmClient\Services\AgentDefinitionParser::class),
                $app->make(\ClarionApp\LlmClient\Services\GitDefinitionFileReader::class),
                $app->make(\ClarionApp\LlmClient\Services\AgentHelperService::class)
            );
        });

        // ResearchAgentProvisioner holds only the already-singleton
        // AgentService — safe as singleton() for the identical reason as
        // AgentService above (111-research-agent, Phase 2).
        $this->app->singleton(\ClarionApp\LlmClient\Services\ResearchAgentProvisioner::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\ResearchAgentProvisioner(
                $app->make(\ClarionApp\LlmClient\Services\AgentService::class),
            );
        });

        // CodingAgentProvisioner holds only the already-singleton
        // AgentService — safe as singleton() for the identical reason as
        // ResearchAgentProvisioner above (112-coding-agent, Foundational).
        $this->app->singleton(\ClarionApp\LlmClient\Services\CodingAgentProvisioner::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\CodingAgentProvisioner(
                $app->make(\ClarionApp\LlmClient\Services\AgentService::class),
            );
        });

        // DataAgentProvisioner holds only the already-singleton
        // AgentService — safe as singleton() for the identical reason as
        // ResearchAgentProvisioner/CodingAgentProvisioner above
        // (113-data-agent, Foundational).
        $this->app->singleton(\ClarionApp\LlmClient\Services\DataAgentProvisioner::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\DataAgentProvisioner(
                $app->make(\ClarionApp\LlmClient\Services\AgentService::class),
            );
        });

        // SchedulerAgentProvisioner holds only the already-singleton
        // AgentService — safe as singleton() for the identical reason as
        // ResearchAgentProvisioner/CodingAgentProvisioner/DataAgentProvisioner
        // above.
        $this->app->singleton(\ClarionApp\LlmClient\Services\SchedulerAgentProvisioner::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\SchedulerAgentProvisioner(
                $app->make(\ClarionApp\LlmClient\Services\AgentService::class),
            );
        });

        // OwnerScopedResultFilter holds no state of its own — every call
        // resolves its inputs fresh (113-data-agent, Foundational, D5) —
        // safe as singleton() for the same reason as PathContainment above.
        $this->app->singleton(\ClarionApp\LlmClient\Services\OwnerScopedResultFilter::class, function () {
            return new \ClarionApp\LlmClient\Services\OwnerScopedResultFilter();
        });

        // PathContainment holds no state of its own — every call resolves
        // its inputs fresh (112-coding-agent, Foundational, D4) — safe as
        // singleton() for the same reason as UrlValidator's own static-only
        // shape would be, were it ever registered.
        $this->app->singleton(\ClarionApp\LlmClient\Services\PathContainment::class, function () {
            return new \ClarionApp\LlmClient\Services\PathContainment();
        });

        // GitDefinitionFileReader holds no state (every call is a fresh
        // filesystem/process read); AgentDivergenceChecker holds only the
        // already-singleton GitDefinitionFileReader — both safe as
        // singleton() for the identical reason as AgentQuery/AgentService
        // above (087-agent-model-versioning, Phase 5/US3).
        $this->app->singleton(\ClarionApp\LlmClient\Services\GitDefinitionFileReader::class, function () {
            return new \ClarionApp\LlmClient\Services\GitDefinitionFileReader();
        });

        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentDivergenceChecker::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AgentDivergenceChecker(
                $app->make(\ClarionApp\LlmClient\Services\GitDefinitionFileReader::class)
            );
        });

        // AgentVersionResolver holds only the already-singleton
        // AgentDefinitionParser — safe as singleton() for the identical
        // reason as every other binding above (087-agent-model-versioning,
        // Phase 6/Polish). Not yet called from any conversation-start path
        // (research.md D12) — registered here so it is ready to consume
        // for roadmap item 4.2.1.
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentVersionResolver::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AgentVersionResolver(
                $app->make(\ClarionApp\LlmClient\Services\AgentDefinitionParser::class)
            );
        });

        // AgentDefinitionValidator holds only the already-singleton
        // AgentDefinitionParser -- safe as singleton() for the identical
        // reason as every other binding above (088-agent-definition-validator).
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentDefinitionValidator::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AgentDefinitionValidator(
                $app->make(\ClarionApp\LlmClient\Services\AgentDefinitionParser::class)
            );
        });

        // AgentDefinitionScaffolder holds only the already-singleton
        // AgentDefinitionParser/AgentDefinitionValidator -- safe as
        // singleton() for the identical reason as every other binding above
        // (089-agent-scaffolding-cli).
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentDefinitionScaffolder::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AgentDefinitionScaffolder(
                $app->make(\ClarionApp\LlmClient\Services\AgentDefinitionParser::class),
                $app->make(\ClarionApp\LlmClient\Services\AgentDefinitionValidator::class)
            );
        });

        // AgentDefinitionScaffoldWriter is stateless and filesystem-only --
        // holds no collaborators at all (089-agent-scaffolding-cli).
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentDefinitionScaffoldWriter::class, function () {
            return new \ClarionApp\LlmClient\Services\AgentDefinitionScaffoldWriter();
        });

        // AgentKindRegistry holds only in-memory, boot-time-registered
        // AgentKind value objects -- safe as singleton() for the identical
        // reason as StructuredOutputPresetRegistry above
        // (089-agent-scaffolding-cli).
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentKindRegistry::class, function () {
            return new \ClarionApp\LlmClient\Services\AgentKindRegistry();
        });

        // AgentStartingPointCatalog holds only its validator collaborator
        // and in-memory, boot-time-registered AgentStartingPoint value
        // objects -- safe as singleton() for the identical reason as
        // AgentKindRegistry above.
        $this->app->singleton(\ClarionApp\LlmClient\Services\AgentStartingPointCatalog::class, function ($app) {
            return new \ClarionApp\LlmClient\Services\AgentStartingPointCatalog(
                $app->make(\ClarionApp\LlmClient\Services\AgentDefinitionValidator::class)
            );
        });
    }

    /**
     * Register provider factory callables with the ProviderRegistry.
     */
    protected function registerProviders(): void
    {
        $registry = $this->app->make(ProviderRegistry::class);

        // Register OpenAI provider factory
        $registry->register(
            ProviderType::OpenAI,
            fn (Server $server) => new OpenAiProvider($server, $this->httpClientFor(ProviderType::OpenAI))
        );

        // Register Anthropic provider factory
        $registry->register(
            ProviderType::Anthropic,
            fn (Server $server) => new AnthropicProvider($server, $this->httpClientFor(ProviderType::Anthropic))
        );

        // Register llama.cpp provider factory
        $registry->register(
            ProviderType::LlamaCpp,
            fn (Server $server) => new LlamaCppProvider($server, $this->httpClientFor(ProviderType::LlamaCpp))
        );

        // Set default factory to OpenAI for legacy records
        $registry->default(
            fn (Server $server) => new OpenAiProvider($server, $this->httpClientFor(ProviderType::OpenAI))
        );
    }

    /**
     * Build an HTTP client honouring the provider's configured timeout.
     */
    protected function httpClientFor(ProviderType $type): Client
    {
        $config = ['timeout' => (int) config('llm-client.providers.'.$type->value.'.timeout', 240)];

        // Test-only seam: nothing binds this in production.
        if ($this->app->bound('llm-client.http_handler')) {
            $config['handler'] = $this->app->make('llm-client.http_handler');
        }

        return new Client($config);
    }

    /**
     * Register built-in structured output presets with the registry.
     */
    protected function registerPresets(): void
    {
        $registry = $this->app->make(StructuredOutputPresetRegistry::class);

        // 099-result-aggregation: the delegation_result shape is mandatory
        // delegation infrastructure, never a caller-choosable preset —
        // registered unconditionally, outside the presets.enabled-gated
        // loop below (research.md D1).
        $registry->register(new DelegationResultPreset());

        $enabled = config('llm-client.presets.enabled', ['decision', 'summary', 'extraction']);

        $presetClasses = [
            'decision' => DecisionPreset::class,
            'summary' => SummaryPreset::class,
            'extraction' => ExtractionPreset::class,
        ];

        foreach ($presetClasses as $name => $class) {
            if (in_array($name, $enabled)) {
                $registry->register(new $class());
            }
        }
    }

    /**
     * Register built-in ready-made agent kinds with the registry
     * (089-agent-scaffolding-cli, contracts §5).
     */
    protected function registerAgentKinds(): void
    {
        $registry = $this->app->make(\ClarionApp\LlmClient\Services\AgentKindRegistry::class);
        $enabled = config('llm-client.agent_definitions.kinds.enabled', ['research', 'coding']);

        $kinds = [
            'research' => fn () => \ClarionApp\LlmClient\ValueObjects\AgentKind::research(),
            'coding' => fn () => \ClarionApp\LlmClient\ValueObjects\AgentKind::coding(),
        ];

        foreach ($kinds as $slug => $factory) {
            if (in_array($slug, $enabled, true)) {
                $registry->register($factory());
            }
        }
    }

    /**
     * Register built-in ready-made agent starting points with the
     * catalog. Adding a fifth starting point costs one new YAML file
     * under src/Templates/ plus one new entry here -- zero change to the
     * listing controller, the creation controller, or
     * AgentStartingPointCatalog itself.
     */
    protected function registerAgentStartingPoints(): void
    {
        $catalog = $this->app->make(\ClarionApp\LlmClient\Services\AgentStartingPointCatalog::class);
        $enabled = config('llm-client.agent_definitions.starting_points.enabled', [
            'research', 'coding', 'data', 'scheduler',
        ]);

        $startingPoints = [
            'research' => fn () => new \ClarionApp\LlmClient\ValueObjects\AgentStartingPoint(
                'research',
                'A ready-made agent that answers questions by fetching and citing sources it can actually reach, rather than acting or asserting from memory.',
                \ClarionApp\LlmClient\Services\ResearchAgentProvisioner::TEMPLATE_PATH,
            ),
            'coding' => fn () => new \ClarionApp\LlmClient\ValueObjects\AgentStartingPoint(
                'coding',
                'A ready-made agent that reads, edits, and tests code inside a single registered project, holding every file change for confirmation.',
                \ClarionApp\LlmClient\Services\CodingAgentProvisioner::TEMPLATE_PATH,
            ),
            'data' => fn () => new \ClarionApp\LlmClient\ValueObjects\AgentStartingPoint(
                'data',
                'A ready-made agent that answers questions from queryable data sources, read-only, always naming its source and period.',
                \ClarionApp\LlmClient\Services\DataAgentProvisioner::TEMPLATE_PATH,
            ),
            'scheduler' => fn () => new \ClarionApp\LlmClient\ValueObjects\AgentStartingPoint(
                'scheduler',
                'A ready-made agent for unattended, trigger-driven work -- runs pre-authorized actions on a schedule or condition and reports the outcome, with no one present to confirm anything mid-run.',
                \ClarionApp\LlmClient\Services\SchedulerAgentProvisioner::TEMPLATE_PATH,
            ),
        ];

        foreach ($startingPoints as $slug => $factory) {
            if (in_array($slug, $enabled, true)) {
                $catalog->register($factory());
            }
        }
    }
}
