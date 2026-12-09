<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\CostRollupQuery;
use ClarionApp\LlmClient\Services\RunTraceRecorder;
use ClarionApp\LlmClient\Services\TaskBudgetService;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\Integration\Harness\DrivesDatabaseQueue;
use Tests\TestCase;

/**
 * A one-shot record never picks up a run or a task left in `Context` by the
 * work that called it: not in the calling process, not inside a queued job
 * that was dispatched while a conversation run and its task were current
 * (the job carries them through the queue), and not with run tracing off.
 * The record carries its own run (or none) and no task; the leftover values
 * are back in `Context` once `ask()` returns, whether it succeeded or
 * failed, and nothing is left behind when nothing was set before. The
 * leftover run's task cannot adopt the record later, and its total is
 * unchanged.
 */
class OneShotAmbientContextJourneyTest extends TestCase
{
    use DrivesDatabaseQueue;
    use OneShotJourney;

    private Conversation $leftoverConversation;

    /** R0: a conversation run that was current when the one-shot was asked for. */
    private string $leftoverRunId;

    /** B0: that run's task. */
    private string $leftoverTaskId;

    protected function setUp(): void
    {
        parent::setUp();
        AskOneShotInQueuedJob::reset();
        config(['llm-client.run_trace.enabled' => true]);

        $this->leftoverConversation = Conversation::create([
            'server_id' => (string) $this->decoyServer->id,
            'model' => self::DECOY_MODEL,
            'title' => 'The conversation that was running',
            'user_id' => (string) $this->journeyUser->id,
            'channel' => 'web',
        ]);
        $this->leftoverRunId = $this->app->make(RunTraceRecorder::class)->openRun(
            RunKind::Interactive,
            (string) $this->journeyUser->id,
            $this->leftoverConversation->id,
            streamed: false,
        );
        $task = $this->app->make(TaskBudgetService::class)->forNewRun($this->leftoverConversation, null, false, $this->leftoverRunId);
        $this->assertNotNull($task, 'precondition: the leftover run has a task');
        $this->leftoverTaskId = (string) $task->id;
        $this->leftoverConversation = $this->leftoverConversation->fresh();

        // Earlier spend of that run, already in its task.
        $this->setLeftoverContext();
        UsageRecord::create([
            'conversation_id' => $this->leftoverConversation->id,
            'user_id' => (string) $this->journeyUser->id,
            'attempt_group_id' => (string) Str::uuid(),
            'input_tokens' => 50,
            'output_tokens' => 10,
            'total_tokens' => 60,
            'model' => self::DECOY_MODEL,
            'provider_type' => 'openai',
            'total_cost' => '0.0200000000',
        ]);
        $this->clearContext();

        $earlier = UsageRecord::query()->where('task_budget_id', $this->leftoverTaskId)->get();
        $this->assertCount(1, $earlier, 'precondition: the task has its earlier spend');
        $this->assertSame($this->leftoverRunId, $earlier->first()->run_id, 'precondition: the earlier spend belongs to R0');
    }

    protected function tearDown(): void
    {
        $this->clearContext();
        AskOneShotInQueuedJob::reset();
        parent::tearDown();
    }

    private function setLeftoverContext(): void
    {
        Context::add('run_id', $this->leftoverRunId);
        Context::add('task_budget_id', $this->leftoverTaskId);
    }

    private function clearContext(): void
    {
        Context::forget('run_id');
        Context::forget('task_budget_id');
    }

    private function assertLeftoverContextBack(string $when): void
    {
        $this->assertTrue(Context::has('run_id'), "{$when}: run_id is in Context again");
        $this->assertSame($this->leftoverRunId, Context::get('run_id'), "{$when}: Context holds R0 again");
        $this->assertTrue(Context::has('task_budget_id'), "{$when}: task_budget_id is in Context again");
        $this->assertSame($this->leftoverTaskId, Context::get('task_budget_id'), "{$when}: Context holds B0 again");
    }

    private function assertAnswered(OneShotResult $result): void
    {
        $this->assertTrue(
            $result->succeeded(),
            'the request was answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
    }

    /** @return list<string> */
    private function usageIds(): array
    {
        return UsageRecord::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return list<string> */
    private function runIds(): array
    {
        return AgentRun::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /** The one record the request wrote. */
    private function newRecord(array $usageBefore, OneShotResult $result): UsageRecord
    {
        $new = UsageRecord::query()->whereNotIn('id', $usageBefore)->get();
        $this->assertCount(1, $new, 'the request wrote exactly one usage record');
        $record = $new->first();
        $this->assertSame(self::ONE_SHOT_SOURCE, $record->source);
        $this->assertNull($record->conversation_id);
        $this->assertSame($record->id, $result->usageRecordId, 'the result names the record');

        return $record;
    }

    /** The one run the request opened: a system run for the source, not R0. */
    private function newRun(array $runsBefore): AgentRun
    {
        $new = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $new, 'the request opened exactly one run');
        $run = $new->first();
        $this->assertNotSame($this->leftoverRunId, (string) $run->id);
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame(self::ONE_SHOT_SOURCE, $run->source);
        $this->assertNull($run->conversation_id);

        return $run;
    }

    /** R0's task cannot take the record, and its total did not move. */
    private function assertLeftoverTaskUntouched(UsageRecord $record, array $taskTotalBefore): void
    {
        $this->assertEquals(
            $taskTotalBefore,
            $this->app->make(CostRollupQuery::class)->taskTotal($this->leftoverTaskId),
            "B0's total is unchanged",
        );

        $adopting = $this->app->make(TaskBudgetService::class)->openLazily($this->leftoverConversation, $this->leftoverRunId);
        $this->assertNull($record->fresh()->task_budget_id, 'a lazily opened task for R0 did not adopt the record');
        $this->assertSame(
            0,
            UsageRecord::query()->where('task_budget_id', $adopting->id)->where('source', self::ONE_SHOT_SOURCE)->count(),
            'no one-shot record belongs to the lazily opened task',
        );
    }

    #[Test]
    public function a_leftover_run_and_task_in_the_calling_process_are_not_taken_and_come_back(): void
    {
        $usageBefore = $this->usageIds();
        $runsBefore = $this->runIds();
        $taskTotalBefore = $this->app->make(CostRollupQuery::class)->taskTotal($this->leftoverTaskId);

        $this->setLeftoverContext();
        $result = $this->oneShot()->ask($this->request());

        $this->assertLeftoverContextBack('after ask() returned');
        $this->clearContext();

        $this->assertAnswered($result);
        $run = $this->newRun($runsBefore);
        $record = $this->newRecord($usageBefore, $result);
        $this->assertSame((string) $run->id, $record->run_id, 'the record carries its own run');
        $this->assertNotSame($this->leftoverRunId, $record->run_id);
        $this->assertNull($record->task_budget_id, 'the record belongs to no task');
        $this->assertLeftoverTaskUntouched($record, $taskTotalBefore);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function inside_a_queued_job_dispatched_during_a_run_the_carried_run_and_task_are_not_taken(): void
    {
        $usageBefore = $this->usageIds();
        $runsBefore = $this->runIds();
        $taskTotalBefore = $this->app->make(CostRollupQuery::class)->taskTotal($this->leftoverTaskId);

        // The job is dispatched while R0 and B0 are current, so it carries them.
        $this->setLeftoverContext();
        $this->onDatabaseQueue(fn () => $this->app->make(Dispatcher::class)->dispatch(new AskOneShotInQueuedJob(
            (string) $this->journeyUser->id,
            (string) $this->namedServer->id,
        )));
        $this->clearContext();
        $this->assertSame(1, $this->queuedJobs(AskOneShotInQueuedJob::class), 'the job is waiting on the database queue');

        $this->workDatabaseQueueOnce('default');

        $this->assertSame(0, $this->queuedJobs(AskOneShotInQueuedJob::class), 'a worker took the job');
        $this->assertTrue(AskOneShotInQueuedJob::$ran, 'the job ran');
        $this->assertSame(
            ['run_id' => $this->leftoverRunId, 'task_budget_id' => $this->leftoverTaskId],
            AskOneShotInQueuedJob::$contextBefore,
            'inside the job, Context held the R0 and B0 it was dispatched with',
        );
        $this->assertSame(
            ['run_id' => $this->leftoverRunId, 'task_budget_id' => $this->leftoverTaskId],
            AskOneShotInQueuedJob::$contextAfter,
            'inside the job, Context held R0 and B0 again after ask() returned',
        );

        $result = AskOneShotInQueuedJob::$result;
        $this->assertNotNull($result, 'the job recorded the outcome of ask()');
        $this->assertAnswered($result);
        $run = $this->newRun($runsBefore);
        $record = $this->newRecord($usageBefore, $result);
        $this->assertSame((string) $run->id, $record->run_id, 'the record carries its own run');
        $this->assertNotSame($this->leftoverRunId, $record->run_id);
        $this->assertNull($record->task_budget_id, 'the record belongs to no task');
        $this->assertLeftoverTaskUntouched($record, $taskTotalBefore);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function with_run_tracing_off_the_record_has_no_run_rather_than_the_leftover_one(): void
    {
        config(['llm-client.run_trace.enabled' => false]);
        $usageBefore = $this->usageIds();
        $runsBefore = $this->runIds();
        $taskTotalBefore = $this->app->make(CostRollupQuery::class)->taskTotal($this->leftoverTaskId);

        $this->setLeftoverContext();
        $result = $this->oneShot()->ask($this->request());

        $this->assertLeftoverContextBack('after ask() returned with tracing off');
        $this->clearContext();

        $this->assertAnswered($result);
        $this->assertSame($runsBefore, $this->runIds(), 'no run was opened with tracing off');
        $record = $this->newRecord($usageBefore, $result);
        $this->assertNull($record->run_id, 'the record has no run, not R0');
        $this->assertNull($record->task_budget_id, 'the record belongs to no task');
        $this->assertLeftoverTaskUntouched($record, $taskTotalBefore);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function with_nothing_in_context_before_nothing_is_left_after(): void
    {
        $this->assertFalse(Context::has('run_id'), 'precondition: no run in Context');
        $this->assertFalse(Context::has('task_budget_id'), 'precondition: no task in Context');
        $usageBefore = $this->usageIds();
        $runsBefore = $this->runIds();

        $result = $this->oneShot()->ask($this->request());

        $this->assertFalse(Context::has('run_id'), 'no run id is left in Context');
        $this->assertFalse(Context::has('task_budget_id'), 'no task id is left in Context');

        $this->assertAnswered($result);
        $run = $this->newRun($runsBefore);
        $record = $this->newRecord($usageBefore, $result);
        $this->assertSame((string) $run->id, $record->run_id, 'the record carries its own run');
        $this->assertNull($record->task_budget_id);
    }

    #[Test]
    public function a_failing_request_also_puts_the_leftover_run_and_task_back(): void
    {
        $this->namedStandIn->stop();
        $usageBefore = $this->usageIds();
        $taskTotalBefore = $this->app->make(CostRollupQuery::class)->taskTotal($this->leftoverTaskId);

        $this->setLeftoverContext();
        $result = $this->oneShot()->ask($this->request());

        $this->assertLeftoverContextBack('after a failing ask() returned');
        $this->clearContext();

        $this->assertFalse($result->succeeded(), 'the request to a stopped server failed');
        $this->assertSame($usageBefore, $this->usageIds(), 'nothing was recorded');
        $this->assertEquals(
            $taskTotalBefore,
            $this->app->make(CostRollupQuery::class)->taskTotal($this->leftoverTaskId),
            "B0's total is unchanged",
        );
        $this->assertDecoyUntouched();
    }
}

/**
 * Background work that asks for a one-shot answer, as another package's job
 * would. It notes what `Context` held around the call.
 */
class AskOneShotInQueuedJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public static bool $ran = false;

    /** @var array{run_id: mixed, task_budget_id: mixed}|null */
    public static ?array $contextBefore = null;

    /** @var array{run_id: mixed, task_budget_id: mixed}|null */
    public static ?array $contextAfter = null;

    public static ?OneShotResult $result = null;

    public function __construct(
        public string $userId,
        public string $serverId,
    ) {}

    public static function reset(): void
    {
        self::$ran = false;
        self::$contextBefore = null;
        self::$contextAfter = null;
        self::$result = null;
    }

    public function handle(OneShotModelRequests $oneShot): void
    {
        self::$ran = true;
        self::$contextBefore = ['run_id' => Context::get('run_id'), 'task_budget_id' => Context::get('task_budget_id')];
        self::$result = $oneShot->ask(new OneShotRequest(
            userId: $this->userId,
            source: OneShotAmbientContextJourneyTest::ONE_SHOT_SOURCE,
            serverId: $this->serverId,
            model: OneShotAmbientContextJourneyTest::ONE_SHOT_MODEL,
            instructions: OneShotAmbientContextJourneyTest::ONE_SHOT_INSTRUCTIONS,
            text: OneShotAmbientContextJourneyTest::ONE_SHOT_TEXT,
        ));
        self::$contextAfter = ['run_id' => Context::get('run_id'), 'task_budget_id' => Context::get('task_budget_id')];
    }
}
