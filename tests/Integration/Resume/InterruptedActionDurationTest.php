<?php

namespace Tests\Integration\Resume;

use ClarionApp\LlmClient\Jobs\AgentStreamStepJob;
use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\AgentLoopService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\DrivesDatabaseQueue;
use Tests\Integration\Harness\HelperResumeJourneys;
use Tests\Integration\Harness\ProviderRetryJourneys;
use Tests\Support\InjectedFault;
use Tests\Support\SnapshotFaultInjector;

/**
 * An action that was open when its worker died is closed at the last moment
 * its worker was seen working, not at the moment somebody noticed.
 *
 * Every journey builds the interrupted state through the real run (a fault
 * at a wired point, the tables put back as the kill left them), moves the
 * clock in steps (the work, the last sign of life, the detection), then runs
 * the real sweep onto a database queue and a real `queue:work --once`. The
 * assertions read the action rows and the run's latency columns.
 */
class InterruptedActionDurationTest extends AssembledSystemTestCase
{
    use DrivesDatabaseQueue;
    use HelperResumeJourneys;
    use ProviderRetryJourneys;

    private const START = '2026-12-02 10:00:00';

    private const WORKED_SECONDS = 20;

    private const DOWNTIME_SECONDS = 600;

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        $this->tearDownTaskBudgetJourney();
        parent::tearDown();
    }

    private function start(): Carbon
    {
        return Carbon::parse(self::START, 'UTC');
    }

    private function stamp(Carbon $at): string
    {
        return $at->copy()->utc()->format('Y-m-d H:i:s.u');
    }

    private function stampOf(?string $column): string
    {
        $this->assertNotNull($column, 'the column is set');

        return $this->stamp(Carbon::parse($column, 'UTC'));
    }

    /** The synchronous task, killed while its first model call is in flight, at the start instant. */
    private function runKilledDuringModelCall(): Conversation
    {
        $this->scenario = 'interrupted_action_duration_model_call';
        config(['llm-client.progress.liveness_interval_seconds' => 0]);
        $this->setupLedgerJourney();
        $this->faultOnModelCalls();
        Carbon::setTestNow($this->start());
        $conversation = $this->syncConversation();
        $this->scriptLedgerSteps(1);

        $this->killAt(
            fn () => $this->app->make(AgentLoopService::class)->run($conversation, 'Write to the ledger.'),
            'during_model_call',
            1,
        );

        return $conversation;
    }

    /** The worker's last sign of life, written by the real producer, $seconds after the start. */
    private function workerSeenAlive(Conversation $conversation, int $seconds): Carbon
    {
        $at = $this->start()->addSeconds($seconds);
        Carbon::setTestNow($at);
        app(ActionLiveness::class)->beat($this->latestRun($conversation)->id);
        $this->assertSame(
            $this->stamp($at),
            $this->stampOf(DB::table('agent_runs')->where('id', $this->latestRun($conversation)->id)->value('last_alive_at')),
            'precondition: the run\'s last sign of life is the worker\'s last beat',
        );

        return $at;
    }

    /** The sweep finds the dead run at $detected, and a worker resumes it. */
    private function sweepAndWork(Conversation $conversation, Carbon $detected): void
    {
        Carbon::setTestNow($detected);
        $run = $this->latestRun($conversation);
        $this->assertTrue(
            Carbon::parse($run->lease_expires_at, 'UTC')->lessThan($detected),
            'precondition: the dead worker\'s lease has lapsed by the time of detection',
        );

        $this->runCommandOnDatabaseQueue('llm-client:resume-interrupted-runs');
        $this->assertSame(1, $this->queuedJobs(ResumeInterruptedRunJob::class), 'the sweep handed the run to one job');
        $output = $this->workDatabaseQueueUntilDone(ResumeInterruptedRunJob::class, (string) config('llm-client.resume.queue', 'default'));
        $this->assertStringNotContainsString('FAIL', $output, 'the job did not fail: '.$output);
    }

    private function actionOf(string $runId, string $type, string $outcome, ?string $target = null): object
    {
        $query = DB::table('agent_run_actions')->where('run_id', $runId)->where('action_type', $type)->where('outcome', $outcome);
        if ($target !== null) {
            $query->where('target', $target);
        }
        $rows = $query->get();
        $this->assertCount(1, $rows, "exactly one {$type} action ended {$outcome}".($target !== null ? " ({$target})" : ''));

        return $rows->first();
    }

    private function assertEndedAt(object $action, Carbon $expected, string $what): void
    {
        $this->assertSame(
            $this->stamp($expected),
            $this->stampOf($action->ended_at),
            "{$what}: it ends at {$this->stamp($expected)}, not when the interruption was noticed",
        );
        $expectedMs = (int) round(Carbon::parse($action->started_at, 'UTC')->diffInMicroseconds($expected) / 1000);
        $this->assertSame($expectedMs, (int) $action->duration_ms, "{$what}: its duration is the working time ({$expectedMs} ms), not the downtime");
    }

    // ---------------------------------------------------------------
    // The lost model call
    // ---------------------------------------------------------------

    #[Test]
    public function r4a_a_lost_model_call_ends_at_the_last_sign_of_its_worker(): void
    {
        $conversation = $this->runKilledDuringModelCall();
        $run = $this->latestRun($conversation);
        $lastSign = $this->workerSeenAlive($conversation, self::WORKED_SECONDS);

        $this->sweepAndWork($conversation, $this->start()->addSeconds(self::DOWNTIME_SECONDS));

        $this->assertSame('completed', $this->latestRun($conversation)->end_state, 'the resumed task finishes');
        $call = $this->actionOf($run->id, 'llm_request', 'unfinished');
        $this->assertSame('interrupted', $call->failure_reason);
        $this->assertEndedAt($call, $lastSign, 'the lost model call');
    }

    #[Test]
    public function an_action_with_no_sign_after_its_start_records_zero_working_time(): void
    {
        $conversation = $this->runKilledDuringModelCall();
        $run = $this->latestRun($conversation);
        $this->assertNull($run->last_alive_at, 'precondition: the worker was never seen after the model call started');

        $this->sweepAndWork($conversation, $this->start()->addSeconds(self::DOWNTIME_SECONDS));

        $call = $this->actionOf($run->id, 'llm_request', 'unfinished');
        $this->assertSame('interrupted', $call->failure_reason, 'the action still says it was interrupted');
        $this->assertEndedAt($call, Carbon::parse($call->started_at, 'UTC'), 'a call with no sign of life after its start');
        $this->assertSame(0, (int) $call->duration_ms);
    }

    // ---------------------------------------------------------------
    // An effectful tool whose outcome is unknown
    // ---------------------------------------------------------------

    #[Test]
    public function r4b_an_outcome_unknown_tool_excludes_the_downtime(): void
    {
        $this->scenario = 'interrupted_action_duration_outcome_unknown';
        config(['llm-client.progress.liveness_interval_seconds' => 0]);
        $this->setupLedgerJourney();
        Carbon::setTestNow($this->start());
        $conversation = $this->syncConversation();
        $this->scriptLedgerSteps(1);

        // The ledger write ran (its effect fired) and the worker died before the result was recorded.
        $this->killAt(
            fn () => $this->app->make(AgentLoopService::class)->run($conversation, 'Write to the ledger.'),
            'after_tool_effect',
            1,
        );
        $run = $this->latestRun($conversation);
        $lastSign = $this->workerSeenAlive($conversation, self::WORKED_SECONDS);

        $this->sweepAndWork($conversation, $this->start()->addSeconds(self::DOWNTIME_SECONDS));

        $finished = $this->latestRun($conversation);
        $this->assertSame('completed', $finished->end_state);
        $this->assertSame(1, $this->effectLedger->count('ledger.write'), 'the effect is not run again');
        $this->assertEqualsWithDelta(
            self::WORKED_SECONDS * 1000,
            (int) $finished->tool_exec_ms,
            100,
            'the run\'s tool time is the tool\'s working time, not the ten minutes it was down',
        );
        $this->assertGreaterThanOrEqual(0, (int) $finished->product_ms);
        $clamped = array_filter($this->ledger()->observedLogs, fn (array $log) => str_contains($log['message'], 'product_ms clamped'));
        $this->assertSame([], array_values($clamped), 'no latency figure had to be clamped');

        $tool = $this->actionOf($run->id, 'tool_invocation', 'failure', 'execute_operation');
        $this->assertSame('interrupted — outcome unknown', $tool->failure_reason);
        $this->assertEndedAt($tool, $lastSign, 'the outcome-unknown tool call');
    }

    // ---------------------------------------------------------------
    // An effect-free tool that is run again
    // ---------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function lostEffectFreeCallPoints(): array
    {
        return [
            'the worker died inside the call' => ['after_tool_started'],
            'the worker died after opening the call\'s action, before recording the call' => ['before_tool_started'],
        ];
    }

    #[Test]
    #[DataProvider('lostEffectFreeCallPoints')]
    public function r4d_an_effect_free_tool_run_again_leaves_no_action_counting_the_downtime(string $point): void
    {
        $this->scenario = 'interrupted_action_duration_rerun';
        config(['llm-client.progress.liveness_interval_seconds' => 0]);
        $this->setupLedgerJourney();
        Carbon::setTestNow($this->start());
        $conversation = $this->syncConversation();
        $this->scriptLedgerSteps(1);

        // The ledger write finished; the worker died inside the second call, an effect-free one.
        $this->killAt(
            fn () => $this->app->make(AgentLoopService::class)->run($conversation, 'Write to the ledger.'),
            $point,
            2,
        );
        $run = $this->latestRun($conversation);
        $lastSign = $this->workerSeenAlive($conversation, self::WORKED_SECONDS);

        $this->sweepAndWork($conversation, $this->start()->addSeconds(self::DOWNTIME_SECONDS));

        $finished = $this->latestRun($conversation);
        $this->assertSame('completed', $finished->end_state);
        $this->assertLessThan(
            self::DOWNTIME_SECONDS * 1000 / 2,
            (int) $finished->tool_exec_ms,
            'the run\'s tool time does not include the ten minutes it was down',
        );
        $clamped = array_filter($this->ledger()->observedLogs, fn (array $log) => str_contains($log['message'], 'product_ms clamped'));
        $this->assertSame([], array_values($clamped), 'no latency figure had to be clamped');

        $interrupted = DB::table('agent_run_actions')
            ->where('run_id', $run->id)->where('action_type', 'tool_invocation')->where('target', 'list_applications')
            ->where('outcome', 'unfinished')->get();
        $this->assertCount(1, $interrupted, 'the interrupted attempt is closed unfinished');
        $this->assertSame('interrupted', $interrupted[0]->failure_reason);
        $this->assertEndedAt($interrupted[0], $lastSign, 'the interrupted effect-free call');
    }

    // ---------------------------------------------------------------
    // A reused helper result
    // ---------------------------------------------------------------

    #[Test]
    public function r4c_a_reused_helper_result_ends_at_the_delegation_end(): void
    {
        $this->scenario = 'interrupted_action_duration_reused_helper';
        $this->setUpHelperJourney();
        $this->entryPath = 'sync';
        $this->fixtureWithModel();
        $root = $this->agent('root-agent');
        $helper = $this->agent('solo-helper');
        $this->assignHelper($root, $helper);
        $this->bindInjector();
        $conversation = $this->rootConversation('sync', $root);
        $this->serveHelperTask('Write the note.', 'Helper note', 'Helper wrote the note.');
        $this->script()->toolRequests([$this->delegateCall('call_solo', $helper, 'Write the note.')]);

        // The helper's work takes 30 s; the parent dies right after the delegation's effect, before it recorded the result.
        $started = now()->copy();
        $this->noteHooks['Helper note'] = fn () => Carbon::setTestNow(now()->addSeconds(30));
        $this->killTreeAt(fn () => $this->app->make(AgentLoopService::class)->run($conversation, 'Ask the helper to write the note.'), 'after_tool_effect', 2);

        $delegation = Delegation::where('parent_conversation_id', $conversation->id)->where('helper_agent_id', $helper->id)->firstOrFail();
        $this->assertSame('completed', $delegation->status, 'precondition: the helper finished before the parent died');
        $this->assertSame($this->stamp($started->copy()->addSeconds(30)), $this->stampOf(DB::table('agent_delegations')->where('id', $delegation->id)->value('completed_at')), 'precondition: it finished 30 s in');
        $run = $this->latestRun($conversation);
        $this->discardUnconsumedScript();
        $this->script()->finalAnswer('The helper wrote the note.');

        $this->sweepAndWork($conversation, $started->copy()->addSeconds(self::DOWNTIME_SECONDS));

        $this->assertSame('completed', $this->latestRun($conversation)->end_state);
        $this->assertSame(['Helper note'], $this->storedNotes(), 'the helper did not run again');
        $call = $this->actionOf($run->id, 'tool_invocation', 'success', 'delegate_to_helper');
        $this->assertEndedAt($call, $started->copy()->addSeconds(30), 'the reused helper result');
    }

    // ---------------------------------------------------------------
    // An interruption nobody detects separately
    // ---------------------------------------------------------------

    #[Test]
    public function an_interruption_never_detected_separately_is_measured_the_same_way(): void
    {
        $this->scenario = 'interrupted_action_duration_takeover';
        $this->expectInterruptedRun = true;
        config(['llm-client.progress.liveness_interval_seconds' => 0, 'llm-client.agent_loop.max_iterations' => 6]);
        $this->setUpRetryJourney();
        $injector = new SnapshotFaultInjector();
        $this->app->instance(\ClarionApp\LlmClient\Contracts\FaultInjector::class, $injector);
        $conversation = $this->conversationFor('stream');
        $this->streamTurns([
            $this->turnChunks('', $this->stepCalls(1), [10, 10]),
            $this->turnChunks('', $this->stepCalls(2), [10, 10]),
        ]);

        $this->send('stream', $conversation, 'Store two notes.')->assertStatus(201);
        $this->assertSame(AgentStreamStepJob::class, $this->workNextJob(), 'step 1 streams and hands the run on');
        $stepTwo = $this->pendingJobs()[0] ?? null;
        $this->assertInstanceOf(AgentStreamStepJob::class, $stepTwo, 'precondition: step 2\'s job waits in the queue');
        $run = $this->runRowFor($conversation);

        // Step 2's worker starts streaming 20 s later and dies after its first chunk.
        $lastSign = Carbon::now()->addSeconds(self::WORKED_SECONDS);
        Carbon::setTestNow($lastSign);
        $injector->arm('mid_stream', 1, ['agent_runs', 'agent_run_steps', 'agent_run_actions', 'messages']);
        $died = false;
        try {
            $this->workNextJob();
        } catch (InjectedFault) {
            $died = true;
            $injector->restore();
        }
        $this->assertTrue($died, 'the worker died mid-stream');
        $this->assertSame($this->stamp($lastSign), $this->stampOf(DB::table('agent_runs')->where('id', $run->id)->value('last_alive_at')), 'precondition: its first chunk was its last sign of life');

        // The queue hands the same job to another worker, long after the lease lapsed: a takeover, no sweep in between.
        $this->pushToDatabaseQueue($stepTwo);
        Carbon::setTestNow($lastSign->copy()->addSeconds(self::DOWNTIME_SECONDS));
        $output = $this->workDatabaseQueueOnce((string) config('llm-client.resume.stream_queue', 'http'), inline: false);
        $this->assertStringNotContainsString('FAIL', $output, 'the job did not fail: '.$output);

        $detected = $this->resumeEventsOf($run->id, 'interruption_detected');
        $this->assertCount(1, $detected, 'precondition: the interruption was detected by the takeover');
        $this->assertSame('takeover', $detected[0]['payload']['detected_by'] ?? null);
        $call = DB::table('agent_run_actions')->where('run_id', $run->id)->where('action_type', 'llm_request')->where('outcome', 'unfinished')->get();
        $this->assertCount(1, $call, 'the lost model call is closed unfinished');
        $this->assertSame($this->stamp($lastSign), $this->stampOf($call[0]->ended_at), 'it ends at its worker\'s last sign of life, not at the takeover');
        $this->assertSame(
            (int) round(Carbon::parse($call[0]->started_at, 'UTC')->diffInMicroseconds($lastSign) / 1000),
            (int) $call[0]->duration_ms,
            'its duration is the working time',
        );
    }
}
