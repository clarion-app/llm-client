<?php

namespace Tests\Feature\OneShot;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\ConsensusRequest;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\Models\EvalCaseResult;
use ClarionApp\LlmClient\Models\EvalJudgment;
use ClarionApp\LlmClient\Models\EvalRun;
use ClarionApp\LlmClient\Models\TaskBudget;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\AgentService;
use ClarionApp\LlmClient\Services\ConsensusFinishLease;
use ClarionApp\LlmClient\Services\ConsensusService;
use ClarionApp\LlmClient\Services\CostRollupQuery;
use ClarionApp\LlmClient\Services\DelegationQuery;
use ClarionApp\LlmClient\Services\EvalRunConsumptionQuery;
use ClarionApp\LlmClient\Services\ManagedTaskQuery;
use ClarionApp\LlmClient\Services\ManagerService;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\RunTraceQuery;
use ClarionApp\LlmClient\Services\RunTraceRecorder;
use ClarionApp\LlmClient\Services\TaskBudgetReport;
use ClarionApp\LlmClient\Services\TaskBudgetService;
use ClarionApp\LlmClient\ValueObjects\EvalCaseOutcome;
use ClarionApp\LlmClient\ValueObjects\EvalRunStatus;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use ClarionApp\LlmClient\ValueObjects\StatedCeilings;
use Dedoc\Scramble\Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Every existing reader that sums or lists usage for a conversation, a
 * delegation, a managed task, a consensus request, an eval run, a task or a
 * conversation run shows exactly the same figure after a one-shot request
 * for the same user on the same day as before it (research.md R6, FR-022).
 *
 * The earlier state is conversation work written by the real metrics path
 * (`MetricsRecorder::recordUsage()` with the run and task in `Context`, as
 * the agent loop leaves them), over delegations, a managed task, consensus
 * requests, an eval run and tasks built through their own services or the
 * same rows their existing tests build. The one-shot record is written by
 * the real `ask()` against the stand-in S, priced, for the same user.
 */
class OneShotExistingReadersTest extends TestCase
{
    use OneShotJourney;

    private const RATES = [
        'reused_input_rate' => '0.50000000',
        'fresh_input_rate' => '3.00000000',
        'output_rate' => '9.00000000',
    ];

    private string $parentRunId;

    private string $managedTaskId;

    private ConsensusRequest $consensusBefore;

    private ConsensusRequest $consensusAfter;

    /** @var array<string, array<string, mixed>> batch results by request id */
    private array $batchResults = [];

    private EvalRun $evalRun;

    private TaskBudget $task;

    private TaskBudget $secondTask;

    private string $taskRunId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);
        $this->seedOperationCatalog();

        // Conversation work and the one-shot are both priced (openai, M).
        $this->app->make(ModelPriceService::class)->setPrice(
            'openai',
            self::ONE_SHOT_MODEL,
            self::RATES,
            Carbon::now()->subHour(),
        );
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'Clarion is a personal assistant written in PHP.',
            'usage' => 'full',
            'input_tokens' => 4000,
            'output_tokens' => 900,
        ]);

        $this->buildDelegationWork();
        $this->buildManagedTaskWork();
        $this->buildConsensusWork();
        $this->buildEvalWork();
        $this->buildTaskWork();
    }

    protected function tearDown(): void
    {
        Context::forget('run_id');
        Context::forget('task_budget_id');
        $this->clearOperationCatalog();
        Mockery::close();

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Tests
    // ---------------------------------------------------------------

    #[Test]
    public function every_existing_reader_shows_the_same_figure_after_a_one_shot_request_for_the_same_user_and_day(): void
    {
        $before = $this->figures();
        $this->assertFixturesCarryWork($before);

        $result = $this->oneShot()->ask($this->request());

        $this->assertSourceRecordWritten($result);
        $this->assertSame($before, $this->figuresAfter(), 'every existing reader shows the figure it showed before the one-shot record');
    }

    #[Test]
    public function a_one_shot_asked_while_a_conversation_run_and_its_task_are_current_leaves_every_reader_unchanged(): void
    {
        $before = $this->figures();
        $this->assertFixturesCarryWork($before);

        // As if a tool inside the conversation turn asked for the one-shot:
        // the delegation's parent run and the task are in Context.
        Context::add('run_id', $this->parentRunId);
        Context::add('task_budget_id', (string) $this->task->id);
        try {
            $result = $this->oneShot()->ask($this->request());
        } finally {
            Context::forget('run_id');
            Context::forget('task_budget_id');
        }

        $record = $this->assertSourceRecordWritten($result);
        $this->assertNotSame($this->parentRunId, $record->run_id, 'the record is not on the conversation run');
        $this->assertNull($record->task_budget_id, 'the record is not on the task');
        $this->assertSame($before, $this->figuresAfter(), 'every existing reader shows the figure it showed before the one-shot record');
    }

    // ---------------------------------------------------------------
    // Figures
    // ---------------------------------------------------------------

    /**
     * Every reader's figure, as plain arrays. The consensus actual cost is
     * computed when a request is finalized, so the "before" figure is the
     * request finalized before the one-shot, and the "after" figure is its
     * twin (identical contributors and usage) finalized after it.
     *
     * @return array<string, mixed>
     */
    private function figures(?ConsensusRequest $consensus = null): array
    {
        $userId = (string) $this->journeyUser->id;
        $costs = $this->app->make(CostRollupQuery::class);
        $consensus ??= $this->finalized($this->consensusBefore);

        $ownAndDelegated = $this->actingAs($this->journeyUser, 'api')
            ->getJson("/api/clarion-app/llm-client/agent-runs/{$this->parentRunId}/cost-with-delegations");
        $ownAndDelegated->assertStatus(200);

        $task = $this->task->fresh();

        return [
            'delegation_query_cost_for_run' => $this->app->make(DelegationQuery::class)->costForRun($userId, $this->parentRunId),
            'delegation_controller_cost' => $ownAndDelegated->json(),
            'managed_task_cost' => $this->app->make(ManagedTaskQuery::class)->costForTask($userId, $this->managedTaskId),
            'consensus_actual_additional_cost' => [
                'status' => $consensus->status,
                'successful_count' => $consensus->successful_count,
                'actual_additional_cost' => $consensus->actual_additional_cost,
            ],
            'eval_run_consumption' => get_object_vars($this->app->make(EvalRunConsumptionQuery::class)->summarize($this->evalRun)),
            'eval_run_judging' => $this->app->make(EvalRunConsumptionQuery::class)->summarizeJudging($this->evalRun),
            'task_total' => $costs->taskTotal((string) $this->task->id),
            'task_totals' => $costs->taskTotals([(string) $this->task->id, (string) $this->secondTask->id]),
            'task_budget_report' => $this->app->make(TaskBudgetReport::class)->compose(
                $task,
                $this->app->make(TaskBudgetService::class)->standing($task),
                TaskBudgetReport::OCCASION_PAUSED,
            ),
            'run_usage_records' => array_map(
                fn (UsageRecord $r) => [(string) $r->id, (int) $r->total_tokens, $r->total_cost],
                $this->app->make(RunTraceQuery::class)->usageRecordsForRun($userId, $this->parentRunId) ?? [],
            ),
            'task_run_usage_records' => array_map(
                fn (UsageRecord $r) => [(string) $r->id, (int) $r->total_tokens, $r->total_cost],
                $this->app->make(RunTraceQuery::class)->usageRecordsForRun($userId, $this->taskRunId) ?? [],
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function figuresAfter(): array
    {
        return $this->figures($this->finalized($this->consensusAfter));
    }

    private function finalized(ConsensusRequest $request): ConsensusRequest
    {
        $request = $request->fresh();
        if ($request->status === 'in_progress') {
            $this->app->make(ConsensusService::class)->finalize($request, $this->batchResults[$request->id]);
            $request = $request->fresh();
        }

        return $request;
    }

    /** Each figure the comparison relies on is non-zero, so "unchanged" means something. */
    private function assertFixturesCarryWork(array $figures): void
    {
        $this->assertGreaterThan(0, $figures['delegation_query_cost_for_run']['total_tokens'], 'fixture: helper usage under the delegation');
        $this->assertGreaterThan(0, $figures['delegation_controller_cost']['own_cost']['total_tokens'], 'fixture: the parent run has its own usage');
        $this->assertGreaterThan(0, $figures['managed_task_cost']['total_tokens'] ?? 0, 'fixture: the managed task has usage');
        $this->assertSame('insufficient_quorum', $figures['consensus_actual_additional_cost']['status'], 'fixture: consensus finalized without a judge');
        $this->assertNotSame(0, bccomp((string) $figures['consensus_actual_additional_cost']['actual_additional_cost'], '0', 10), 'fixture: consensus contributors cost money');
        $this->assertGreaterThan(0, $figures['eval_run_consumption']['totalTokens'], 'fixture: the eval run has usage');
        $this->assertGreaterThan(0, $figures['eval_run_judging']['tokens'], 'fixture: eval judging has usage');
        $this->assertGreaterThan(0, (int) ($figures['task_total']['request_count'] ?? 0), 'fixture: the task has usage');
        $this->assertCount(2, $figures['task_totals'], 'fixture: both tasks have usage');
        $this->assertNotEmpty($figures['run_usage_records'], 'fixture: the parent run lists its usage');
        $this->assertNotEmpty($figures['task_run_usage_records'], 'fixture: the task run lists its usage');
    }

    private function assertSourceRecordWritten(OneShotResult $result): UsageRecord
    {
        $this->assertTrue(
            $result->succeeded(),
            'precondition: the one-shot request was answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );

        $records = UsageRecord::query()->whereNotNull('source')->get();
        $this->assertCount(1, $records, 'exactly one source record exists');
        $record = $records->first();
        $this->assertSame((string) $result->usageRecordId, (string) $record->id);
        $this->assertSame((string) $this->journeyUser->id, (string) $record->user_id, 'the source record is for the same user');
        $this->assertSame(now()->toDateString(), Carbon::parse($record->created_at)->toDateString(), 'the source record is on the same day');
        $this->assertNull($record->conversation_id);
        $this->assertSame(1, bccomp((string) $record->total_cost, '0', 10), 'the source record is priced, so including it would move a total');
        $this->assertGreaterThan(0, (int) $record->total_tokens);

        return $record;
    }

    // ---------------------------------------------------------------
    // Earlier state
    // ---------------------------------------------------------------

    /**
     * One model request of conversation work, through the real metrics path,
     * with the run and task in Context as the agent loop leaves them.
     */
    private function work(string $conversationId, ?string $runId = null, ?string $taskId = null, int $input = 1000, int $output = 200): void
    {
        if ($runId !== null) {
            Context::add('run_id', $runId);
        }
        if ($taskId !== null) {
            Context::add('task_budget_id', $taskId);
        }

        try {
            $this->app->make(MetricsRecorder::class)->recordUsage(
                conversationId: $conversationId,
                userId: (string) $this->journeyUser->id,
                attemptGroupId: (string) Str::uuid(),
                providerUsage: [
                    'prompt_tokens' => $input,
                    'completion_tokens' => $output,
                    'total_tokens' => $input + $output,
                ],
                inputText: 'conversation input',
                outputText: 'conversation output',
                model: self::ONE_SHOT_MODEL,
                providerType: 'openai',
            );
        } finally {
            Context::forget('run_id');
            Context::forget('task_budget_id');
        }
    }

    private function conversation(?Agent $agent = null, string $title = 'Conversation work'): Conversation
    {
        return Conversation::create([
            'user_id' => (string) $this->journeyUser->id,
            'server_id' => (string) $this->namedServer->id,
            'model' => self::ONE_SHOT_MODEL,
            'title' => $title,
            'character' => 'Clarion',
            'channel' => 'web',
            'agent_id' => $agent?->id,
            'agent_version_id' => $agent?->current_version_id,
        ]);
    }

    private function openRun(Conversation $conversation): string
    {
        $runId = $this->app->make(RunTraceRecorder::class)->openRun(
            RunKind::Interactive,
            (string) $this->journeyUser->id,
            $conversation->id,
            streamed: false,
        );
        $this->assertNotNull($runId, 'fixture: run tracing opened a run');

        return $runId;
    }

    private function agent(string $name): Agent
    {
        return $this->app->make(AgentService::class)->create(
            (string) $this->journeyUser->id,
            "name: {$name}-".Str::lower(Str::random(6))."\ninstructions: I am {$name}.",
        );
    }

    /** A parent run that delegated once; usage on both sides. */
    private function buildDelegationWork(): void
    {
        $parent = $this->agent('parent');
        $helper = $this->agent('helper');
        $parentConversation = $this->conversation($parent, 'Parent');
        $helperConversation = $this->conversation($helper, 'Helper');
        $this->parentRunId = $this->openRun($parentConversation);
        $helperRunId = $this->openRun($helperConversation);

        Delegation::create([
            'parent_conversation_id' => $parentConversation->id,
            'parent_agent_id' => $parent->id,
            'helper_agent_id' => $helper->id,
            'helper_conversation_id' => $helperConversation->id,
            'owner_user_id' => (string) $this->journeyUser->id,
            'task' => 'Extract the line items.',
            'depth' => 1,
            'status' => 'completed',
            'parent_run_id' => $this->parentRunId,
            'helper_run_id' => $helperRunId,
            'started_at' => now(),
            'completed_at' => now(),
            'result_status' => 'success',
            'result_summary' => 'Three line items.',
        ]);

        $this->work($parentConversation->id, $this->parentRunId, null, 1200, 300);
        $this->work($helperConversation->id, $helperRunId, null, 2200, 500);
    }

    /** A managed task with the manager's own reasoning and one part's helper work. */
    private function buildManagedTaskWork(): void
    {
        $manager = $this->agent('manager');
        $helper = $this->agent('part-helper');
        $managed = $this->app->make(ManagerService::class)->createManagedTask(
            (string) $this->journeyUser->id,
            $manager->id,
            'Summarise the three reports.',
        );
        $this->managedTaskId = (string) $managed->id;
        [$part] = $this->app->make(ManagerService::class)->planParts($managed, ['Summarise report one.']);

        $helperConversation = $this->conversation($helper, 'Part helper');
        $helperRunId = $this->openRun($helperConversation);
        Delegation::create([
            'parent_conversation_id' => $managed->conversation_id,
            'helper_agent_id' => $helper->id,
            'helper_conversation_id' => $helperConversation->id,
            'helper_run_id' => $helperRunId,
            'owner_user_id' => (string) $this->journeyUser->id,
            'task' => 'Summarise report one.',
            'depth' => 1,
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
            'result_status' => 'success',
            'managed_task_id' => $managed->id,
            'part_id' => $part->id,
        ]);

        $this->work($managed->conversation_id, null, null, 800, 150);
        $this->work($helperConversation->id, $helperRunId, null, 1500, 400);
    }

    /**
     * Two identical consensus requests (two successful contributors and one
     * failed, quorum three, so no judge call): one is finalized before the
     * one-shot, its twin after.
     */
    private function buildConsensusWork(): void
    {
        $coordinator = $this->agent('coordinator');
        $coordinatorConversation = $this->conversation($coordinator, 'Consensus');

        $this->consensusBefore = $this->consensusRequest($coordinatorConversation);
        $this->consensusAfter = $this->consensusRequest($coordinatorConversation);
    }

    private function consensusRequest(Conversation $coordinatorConversation): ConsensusRequest
    {
        $batchId = (string) Str::uuid();
        $request = ConsensusRequest::create([
            'conversation_id' => $coordinatorConversation->id,
            'owner_user_id' => (string) $this->journeyUser->id,
            'coordinator_agent_id' => $coordinatorConversation->agent_id,
            'question' => 'Is it safe to run this migration?',
            'dispatched_count' => 3,
            'quorum_required' => 3,
            'status' => 'in_progress',
            'batch_id' => $batchId,
            'started_at' => now(),
        ] + $this->app->make(ConsensusFinishLease::class)->bornHeld());

        $results = [];
        foreach ([['success', 1100, 250], ['success', 900, 200], ['failure', 300, 50]] as $i => [$status, $in, $out]) {
            $helper = $this->agent('contributor');
            $helperConversation = $this->conversation($helper, 'Contributor');
            $delegation = Delegation::create([
                'parent_conversation_id' => $coordinatorConversation->id,
                'parent_agent_id' => $coordinatorConversation->agent_id,
                'helper_agent_id' => $helper->id,
                'helper_conversation_id' => $helperConversation->id,
                'owner_user_id' => (string) $this->journeyUser->id,
                'task' => 'Is it safe to run this migration?',
                'depth' => 1,
                'status' => $status === 'failure' ? 'failed' : 'completed',
                'batch_id' => $batchId,
                'result_status' => $status,
                'result_summary' => $status === 'failure' ? 'Could not tell.' : 'Yes.',
                'result_output' => $status === 'failure' ? null : json_encode([]),
                'result_undone' => $status === 'failure' ? 'Everything.' : '',
                'result_truncated' => false,
                'started_at' => now()->addSeconds($i),
                'completed_at' => now()->addSeconds($i),
            ]);
            $this->work($helperConversation->id, null, null, $in, $out);

            $results["call_{$i}"] = [
                'delegation_id' => $delegation->id,
                'helper' => 'helper',
                'status' => $status,
                'summary' => $delegation->result_summary,
                'output' => [],
                'undone' => $delegation->result_undone,
                'truncated' => false,
                'reason' => $status === 'failure' ? 'helper_reported' : null,
            ];
        }
        $this->batchResults[$request->id] = $results;

        return $request;
    }

    /** An eval run with one case conversation and one judge conversation. */
    private function buildEvalWork(): void
    {
        $run = new EvalRun();
        $run->suite_id = (string) Str::uuid();
        $run->agent_label = 'home-automation-agent';
        $run->status = EvalRunStatus::Completed;
        $run->case_count = 1;
        $run->started_at = now();
        $run->save();
        $this->evalRun = $run;

        $caseConversation = $this->conversation(null, 'Eval case');
        $judgeConversation = $this->conversation(null, 'Eval judge');

        $result = EvalCaseResult::create([
            'run_id' => $run->id,
            'eval_run_case_id' => (string) Str::uuid(),
            'eval_case_id' => (string) Str::uuid(),
            'eval_case_version_id' => (string) Str::uuid(),
            'conversation_id' => $caseConversation->id,
            'outcome' => EvalCaseOutcome::Pass,
            'produced_response' => 'a response',
            'attempted_actions' => [],
            'expectation_results' => [],
            'error_message' => null,
        ]);
        EvalJudgment::create([
            'id' => (string) Str::uuid(),
            'eval_case_result_id' => $result->id,
            'eval_case_version_id' => (string) Str::uuid(),
            'expectation_index' => 0,
            'criteria' => 'The response must be polite and helpful.',
            'response_text' => 'a response',
            'status' => 'judged',
            'score' => 8,
            'justification' => 'Polite and helpful throughout.',
            'unjudged_reason' => null,
            'model' => 'judge-test-model',
            'server_id' => (string) Str::uuid(),
            'conversation_id' => $judgeConversation->id,
            'consistency_sample_id' => null,
        ]);

        $this->work($caseConversation->id, null, null, 1300, 260);
        $this->work($judgeConversation->id, null, null, 600, 40);
    }

    /** Two tasks with stated ceilings, each with usage from its own run. */
    private function buildTaskWork(): void
    {
        $tasks = $this->app->make(TaskBudgetService::class);

        $conversation = $this->conversation(null, 'Task work');
        $this->taskRunId = $this->openRun($conversation);
        $task = $tasks->forNewRun($conversation, new StatedCeilings(maxSteps: 10, maxSpend: '1.00'), false, $this->taskRunId);
        $this->assertNotNull($task, 'fixture: the task opened');
        $this->task = $task;
        $this->work($conversation->id, $this->taskRunId, (string) $task->id, 1700, 350);
        $this->work($conversation->id, $this->taskRunId, (string) $task->id, 900, 120);

        $second = $this->conversation(null, 'Second task work');
        $secondRunId = $this->openRun($second);
        $secondTask = $tasks->forNewRun($second, new StatedCeilings(maxSteps: 5, maxSpend: '0.50'), false, $secondRunId);
        $this->assertNotNull($secondTask, 'fixture: the second task opened');
        $this->secondTask = $secondTask;
        $this->work($second->id, $secondRunId, (string) $secondTask->id, 500, 100);
    }

    // ---------------------------------------------------------------
    // Operation catalog (agents are created through AgentService)
    // ---------------------------------------------------------------

    private function seedOperationCatalog(): void
    {
        $doc = ['paths' => []];

        $prop = (new \ReflectionClass(ApiManager::class))->getProperty('apiDocsCache');
        $prop->setAccessible(true);
        $prop->setValue(null, $doc);

        $generator = Mockery::mock(Generator::class);
        $generator->shouldReceive('__invoke')->andReturn($doc);
        $this->app->instance(Generator::class, $generator);
    }

    private function clearOperationCatalog(): void
    {
        $prop = (new \ReflectionClass(ApiManager::class))->getProperty('apiDocsCache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }
}
