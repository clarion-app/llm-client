<?php

namespace Tests\Integration\Resume;

use ClarionApp\LlmClient\Contracts\FaultInjector;
use ClarionApp\LlmClient\Jobs\AgentStreamStepJob;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\TaskResumeText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\DrivesDatabaseQueue;
use Tests\Integration\Harness\ProviderRetryJourneys;
use Tests\Support\InjectedFault;
use Tests\Support\SnapshotFaultInjector;

/**
 * Streamed tasks driven through the real stream job, the way a queue worker
 * runs them: each step's job claims the run, streams, runs the step's tools
 * and hands the run on to the next step's job.
 *
 * - With resume switched off a streamed task still runs to its end: the
 *   switch stops checkpoints being written, it does not stop the task.
 * - Ending the conversation while the next step waits in the queue closes
 *   the task as cancelled when that step's job comes up, rather than
 *   leaving it in progress for the abandonment sweep.
 * - A step whose model call was claimed and lost, and that is repeated by a
 *   redelivered job at the spend ceiling, pauses with the ceiling prompt;
 *   the user's "continue" resumes it once.
 */
class ResumeStreamJobJourneyTest extends AssembledSystemTestCase
{
    use DrivesDatabaseQueue;
    use ProviderRetryJourneys;

    private const USAGE = [10, 10];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRetryJourney();
        config(['llm-client.agent_loop.max_iterations' => 6]);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        $this->tearDownTaskBudgetJourney();
        parent::tearDown();
    }

    /** Two note-storing steps, then the answer, as stream turns. */
    private function streamTwoStepsThenAnswer(): void
    {
        $this->streamTurns([
            $this->turnChunks('', $this->stepCalls(1), self::USAGE),
            $this->turnChunks('', $this->stepCalls(2), self::USAGE),
            $this->turnChunks('All done.', [], self::USAGE),
        ]);
    }

    #[Test]
    public function a_streamed_task_with_resume_switched_off_runs_to_its_end(): void
    {
        $this->scenario = 'stream_job_resume_disabled';
        config(['llm-client.resume.enabled' => false]);
        $conversation = $this->conversationFor('stream');
        $this->streamTwoStepsThenAnswer();

        $this->send('stream', $conversation, 'Store two notes, then tell me when done.')->assertStatus(201);
        $worked = $this->workUntilRunEnds($conversation);

        $run = $this->runRowFor($conversation);
        $this->assertSame(3, $worked, 'one stream job per step');
        $this->assertSame('completed', $run->end_state, 'the task runs to its end');
        $this->assertNull($run->checkpoint_version, 'and nothing was checkpointed');
        $this->assertCount(2, $this->noteWrites, 'each step\'s note was written once');
        $this->assertFalse((bool) $conversation->fresh()->is_processing);
        $replies = $this->finalReplies($conversation);
        $this->assertCount(1, $replies);
        $this->assertSame('All done.', $replies[0]->content);
    }

    #[Test]
    public function every_streamed_step_run_by_the_job_records_its_usage_against_the_run_and_the_task(): void
    {
        $this->scenario = 'stream_job_records_usage';
        $conversation = $this->conversationFor('stream');
        $this->streamTwoStepsThenAnswer();

        $this->send('stream', $conversation, 'Store two notes, then tell me when done.')->assertStatus(201);
        $this->workUntilRunEnds($conversation);

        $run = $this->runRowFor($conversation);
        $task = $this->taskRowOf($conversation);
        $records = DB::table('usage_records')->where('conversation_id', $conversation->id)->get();
        $this->assertCount(3, $records, 'one usage record per streamed model call: spend ceilings and cost count them');
        $this->assertSame([$run->id], $records->pluck('run_id')->unique()->values()->all(), 'each stamped with the run');
        $this->assertSame([$task->id], $records->pluck('task_budget_id')->unique()->values()->all(), 'and charged to the task');
        $this->assertSame(0, $records->where('input_estimated', true)->count(), 'from the provider\'s own figures');
    }

    #[Test]
    public function ending_the_conversation_while_the_next_step_is_queued_closes_the_task_as_cancelled(): void
    {
        $this->scenario = 'stream_job_cancelled_while_queued';
        $this->expectInterruptedRun = true;
        $conversation = $this->conversationFor('stream');
        $this->streamTwoStepsThenAnswer();

        $this->send('stream', $conversation, 'Store two notes, then tell me when done.')->assertStatus(201);
        $this->assertSame(AgentStreamStepJob::class, $this->workNextJob(), 'step 1 streams and hands the run on');
        $this->assertCount(1, $this->noteWrites);
        $this->assertCount(1, $this->pendingJobs(), 'precondition: step 2 waits in the queue');

        $this->actingAs($this->fixture()->user, 'api')
            ->postJson('/api/clarion-app/llm-client/conversation/'.$conversation->id.'/end')
            ->assertStatus(200);
        $callsBefore = $this->outage->calls;

        $this->assertSame(AgentStreamStepJob::class, $this->workNextJob(), 'step 2\'s job comes up');

        $run = $this->runRowFor($conversation);
        $this->assertSame($callsBefore, $this->outage->calls, 'no model call after the end');
        $this->assertSame('stopped_early', $run->end_state, 'the task is closed, not left in progress');
        $this->assertSame(app(TaskResumeText::class)->cancelledReason(), $run->end_reason);
        $this->assertSame(0, DB::table('agent_run_steps')->where('run_id', $run->id)->where('end_state', 'in_progress')->count(), 'no step is left open');
        $this->assertCount(1, $this->noteWrites, 'step 2 never ran');
        $this->assertFalse((bool) Conversation::whereKey($conversation->id)->value('is_processing'));
        $this->assertNull($this->workNextJob(), 'nothing more is queued');
    }

    /**
     * A streamed task whose step 2's model call was lost with its worker and whose spend ceiling
     * was reached before the repeat: the redelivered job has paused it with the ceiling prompt.
     */
    private function streamedTaskPausedAtSpendCeiling(string $scenario): Conversation
    {
        $this->scenario = $scenario;
        $this->expectInterruptedRun = true;
        config(['llm-client.progress.liveness_interval_seconds' => 0]);
        $this->priceTheModel();
        $injector = new SnapshotFaultInjector();
        $this->app->instance(FaultInjector::class, $injector);
        $conversation = $this->conversationFor('stream');
        $this->streamTurns([
            $this->turnChunks('', $this->stepCalls(1), self::USAGE),
            $this->turnChunks('', $this->stepCalls(2), self::USAGE), // step 2's call: lost with its worker
            $this->turnChunks('', $this->stepCalls(2), self::USAGE), // its repeat, after "continue"
            $this->turnChunks('All done.', [], self::USAGE),
        ]);

        // Step 1 completes and hands the run on; step 2's claim is made.
        $this->send('stream', $conversation, 'Store two notes, then tell me when done.')->assertStatus(201);
        $this->assertSame(AgentStreamStepJob::class, $this->workNextJob(), 'step 1 streams and hands the run on');
        $stepTwo = $this->pendingJobs()[0] ?? null;
        $this->assertInstanceOf(AgentStreamStepJob::class, $stepTwo, 'precondition: step 2\'s job waits in the queue');
        $this->assertSame(2, (int) $this->taskRowOf($conversation)->steps_used, 'precondition: step 2 has its claim');

        // Step 2's worker starts streaming and dies after its first chunk.
        $injector->arm('mid_stream', 1, ['agent_runs', 'agent_run_steps', 'agent_run_actions', 'messages']);
        $died = false;
        try {
            $this->workNextJob();
        } catch (InjectedFault) {
            $died = true;
            $injector->restore();
        }
        $this->assertTrue($died, 'the worker died mid-stream');
        $this->assertSame(2, $this->outage->calls, 'precondition: step 2\'s model call was made and lost');
        $this->assertCount(1, $this->noteWrites, 'precondition: only step 1\'s note was stored');

        // While the task was down its spend ceiling was lowered to what it has spent.
        DB::table('task_budgets')->where('id', $this->taskRowOf($conversation)->id)->update(['max_spend' => '0.0000000000']);

        // The queue hands step 2's job to another worker after the dead worker's lease lapsed: it repeats the call.
        $this->pushToDatabaseQueue($stepTwo);
        Carbon::setTestNow(now()->addSeconds(2 * (int) config('llm-client.resume.detection_window_seconds', 300)));
        $output = $this->workDatabaseQueueOnce((string) config('llm-client.resume.stream_queue', 'http'), inline: false);
        $this->assertStringNotContainsString('FAIL', $output, 'the redelivered job did not fail: '.$output);

        $this->assertSame(2, $this->outage->calls, 'the repeat made no model call: the ceiling stopped it');
        $task = $this->taskRowOf($conversation);
        $this->assertSame('paused', $task->state, 'the task pauses at its ceiling');
        $this->assertSame('spend', $task->pause_reason);
        $prompt = $this->promptOf($conversation);
        $this->assertNotNull($prompt, 'and asks what to do');
        $this->assertSame('in_progress', $this->runRowFor($conversation)->end_state, 'the run is paused, not failed');
        $this->assertSame(2, (int) $task->steps_used, 'the repeat claimed nothing');

        return $conversation;
    }

    #[Test]
    public function continue_at_the_ceiling_runs_the_stream_job_on_its_first_delivery(): void
    {
        $conversation = $this->streamedTaskPausedAtSpendCeiling('stream_job_continue_first_delivery');
        $runId = $this->runRowFor($conversation)->id;
        $interruptions = fn () => DB::table('agent_run_resume_events')->where('run_id', $runId)->where('kind', 'interruption_detected')->count();
        $before = $interruptions();
        $callsBefore = $this->outage->calls;

        // "Continue" claims the run for the resumed step and queues its stream job.
        $this->onDatabaseQueue(fn () => $this->send('stream', Conversation::findOrFail($conversation->id), 'continue')->assertSuccessful());

        // A worker takes that job, through the database queue, with a real claim. No sweep runs and
        // no time passes: the job must find the run handed to it.
        $output = $this->workDatabaseQueueOnce((string) config('llm-client.resume.stream_queue', 'http'), inline: false);
        $this->assertStringNotContainsString('FAIL', $output, 'the continued step\'s stream job did not fail: '.$output);

        $this->assertSame($callsBefore + 1, $this->outage->calls, 'the job made its model call on its first delivery');
        $this->assertSame($before, $interruptions(), 'no second interruption was detected: the job did not lose its claim to a lease it could not take');
    }

    #[Test]
    public function a_repeated_model_call_at_the_spend_ceiling_pauses_and_continues_once(): void
    {
        $conversation = $this->streamedTaskPausedAtSpendCeiling('stream_job_repeat_at_spend_ceiling');

        // "Continue": the task resumes, once.
        $this->onDatabaseQueue(fn () => $this->send('stream', Conversation::findOrFail($conversation->id), 'continue')->assertSuccessful());
        // Workers take what is queued, with no sweep and no time passing: the continued step's job
        // finds the run handed to it. The journey ends when the repeated call's step has been
        // answered and handed on.
        $repeated = fn () => $this->outage->calls >= 3 && $this->toolTurnsOf($conversation)->count() === 2;
        for ($turn = 0; $turn < 20 && !$repeated() && DB::table('jobs')->count() > 0; $turn++) {
            $output = $this->workDatabaseQueueOnce('http,default', inline: false);
            $this->assertStringNotContainsString('FAIL', $output, 'no job failed: '.$output);
        }

        $this->assertTrue($repeated(), 'the continued task made its repeated call');
        $this->assertSame(3, $this->outage->calls, 'the repeated call was made once');
        $this->assertSame(['note 1', 'note 2'], array_map(fn (array $write) => $write['text'] ?? null, $this->noteWrites), 'each step\'s note was stored once');
        $this->assertCount(2, $this->toolTurnsOf($conversation), 'one assistant message per step: the repeated step has one reply');
        $this->assertSame(2, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->whereNull('tool_data->kind')->count(), 'and no empty or duplicate assistant row was left behind');
        $this->assertSame('in_progress', $this->runRowFor($conversation)->end_state, 'the task goes on to its next step');
        $this->assertSame('running', $this->taskRowOf($conversation)->state);
        $this->assertSame(1, DB::table('agent_questions')->where('conversation_id', $conversation->id)->where('origin', 'task_budget')->count(), 'the ceiling asked once');
        // Claims: step 1, step 2 (its call lost), the new step the continue opens, and the next step: one more than the steps that ran.
        $this->assertLessThanOrEqual(4, (int) $this->taskRowOf($conversation)->steps_used, 'the task is over-counted by at most one claim');
    }
}
