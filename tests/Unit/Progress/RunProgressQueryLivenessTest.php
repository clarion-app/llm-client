<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\ResumeMode;
use ClarionApp\LlmClient\ValueObjects\ToolEffect;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SeedsRunProgress;
use Tests\TestCase;

/**
 * The extended progress view: when the current action began, when it last
 * showed a sign of life, since when it has been silent, what a task that is
 * waiting on the user is waiting for, and how a finished or stopped task
 * ended. Every existing key keeps its meaning (the spec 134 query test stays
 * green beside this one).
 *
 * "Now" is fixed at 10:30:41.12 on 2026-10-12. The silence threshold is the
 * configured default of 180 seconds.
 */
class RunProgressQueryLivenessTest extends TestCase
{
    use SeedsRunProgress;

    private string $userId = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-12 10:30:41.120000', 'UTC'));
        config(['llm-client.run_trace.enabled' => true]);
    }

    protected function tearDown(): void
    {
        $this->clearProgressTables();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function progress(string $runId): array
    {
        return app(RunProgressQuery::class)->forRun(AgentRun::findOrFail($runId));
    }

    private function assertInstant(string $expected, mixed $actual, string $message = ''): void
    {
        $this->assertIsString($actual, $message ?: 'the instant is present');
        $this->assertTrue(
            Carbon::parse($expected, 'UTC')->equalTo(Carbon::parse($actual)),
            ($message ?: 'instant')." expected {$expected}, got {$actual}",
        );
    }

    /**
     * A run whose step has really started a call through RunCheckpoint, so the
     * call's started_at is what production writes. The clock is set to the
     * start while the checkpoint is written, then moved back to "now".
     *
     * @return array{0: string, 1: string, 2: string} run id, step id, call id
     */
    private function runWithStartedCall(string $startedAt, array $runOverrides = []): array
    {
        $runId = $this->seedRun($this->userId, $runOverrides);
        $stepId = (string) Str::uuid();
        DB::table('agent_run_steps')->insert([
            'id' => $stepId,
            'run_id' => $runId,
            'position' => 1,
            'started_at' => $this->stamp($startedAt),
            'end_state' => 'in_progress',
        ]);
        $callId = 'call_'.Str::random(8);

        $now = Carbon::now();
        Carbon::setTestNow(Carbon::parse($startedAt, 'UTC'));
        try {
            $checkpoint = app(RunCheckpoint::class);
            $checkpoint->openRun($runId, ResumeMode::Sync, ResumeDriver::Root, []);
            $checkpoint->openStep($runId, $stepId, 1);
            $checkpoint->recordModelResponse($stepId, '', [
                ['id' => $callId, 'type' => 'function', 'function' => ['name' => 'execute_operation', 'arguments' => json_encode(['operationId' => 'runCommand'])]],
            ]);
            $checkpoint->markStarted($stepId, $callId, ToolEffect::Effectful, (string) Str::uuid(), 300);
        } finally {
            Carbon::setTestNow($now);
        }
        // The run's own sign-of-life columns belong to the case, not to the writer.
        DB::table('agent_runs')->where('id', $runId)->update(['last_alive_at' => $runOverrides['last_alive_at'] ?? null]);

        return [$runId, $stepId, $callId];
    }

    // ---------------------------------------------------------------
    // activity.started_at
    // ---------------------------------------------------------------

    #[Test]
    public function a_running_tool_reports_when_its_call_started(): void
    {
        [$runId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000');

        $activity = $this->progress($runId)['activity'];

        $this->assertSame('running_tool', $activity['kind']);
        $this->assertInstant('2026-10-12 10:02:11.120000', $activity['started_at'] ?? null, 'a running tool carries the start of its call');
    }

    #[Test]
    public function waiting_for_the_model_reports_when_the_open_step_started(): void
    {
        $runId = $this->seedRun($this->userId);
        $this->seedStep($runId, 1, 'completed', 'committed');
        $this->seedStep($runId, 2, 'in_progress', 'open', [], ['started_at' => $this->stamp('2026-10-12 10:25:00')]);

        $activity = $this->progress($runId)['activity'];

        $this->assertSame('waiting_for_model', $activity['kind']);
        $this->assertInstant('2026-10-12 10:25:00', $activity['started_at'] ?? null);
    }

    #[Test]
    public function waiting_on_helpers_reports_the_earliest_start_of_the_open_batch(): void
    {
        $runId = $this->seedRun($this->userId);
        $this->seedStep($runId, 1, 'in_progress', 'model_recorded', ['call_a' => $this->checkpointCall('started', 'delegate_to_helper', 'delegate_to_helper')]);
        $batch = (string) Str::uuid();
        $this->seedDelegation($runId, $this->userId, 'in_progress', $batch, ['started_at' => $this->stamp('2026-10-12 10:22:00')]);
        $this->seedDelegation($runId, $this->userId, 'in_progress', $batch, ['started_at' => $this->stamp('2026-10-12 10:20:30')]);
        $this->seedDelegation($runId, $this->userId, 'completed', $batch, ['started_at' => $this->stamp('2026-10-12 10:21:00')]);

        $activity = $this->progress($runId)['activity'];

        $this->assertSame('waiting_on_helpers', $activity['kind']);
        $this->assertInstant('2026-10-12 10:20:30', $activity['started_at'] ?? null, 'the earliest delegation of the batch');
    }

    #[Test]
    public function a_task_that_is_not_in_an_action_has_no_started_at_and_no_beat(): void
    {
        $between = $this->seedRun($this->userId, ['last_alive_at' => $this->stamp('2026-10-12 10:29:00')]);
        $this->seedStep($between, 1, 'completed', 'committed');

        $retry = $this->seedRun($this->userId, ['resume_state' => 'waiting_provider_retry', 'next_attempt_at' => $this->stamp('2026-10-12 10:31:10')]);
        $this->seedStep($retry, 1, 'in_progress', 'open');

        $over = $this->seedRun($this->userId, ['end_state' => 'completed', 'resume_state' => null, 'ended_at' => $this->stamp('2026-10-12 10:30:00')]);

        foreach (['between_steps' => $between, 'waiting_to_retry' => $retry, 'none' => $over] as $kind => $runId) {
            $activity = $this->progress($runId)['activity'];
            $this->assertSame($kind, $activity['kind']);
            $this->assertArrayNotHasKey('started_at', $activity, "{$kind}: no start time");
            $this->assertArrayNotHasKey('last_alive_at', $activity, "{$kind}: no last sign of life");
            $this->assertArrayNotHasKey('silent_since', $activity, "{$kind}: no silence");
        }
    }

    // ---------------------------------------------------------------
    // activity.last_alive_at
    // ---------------------------------------------------------------

    #[Test]
    public function the_last_sign_of_life_is_shown_when_it_belongs_to_the_current_action(): void
    {
        [$runId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000', ['last_alive_at' => $this->stamp('2026-10-12 10:29:40')]);

        $activity = $this->progress($runId)['activity'];

        $this->assertInstant('2026-10-12 10:29:40', $activity['last_alive_at'] ?? null);
    }

    #[Test]
    public function a_beat_older_than_the_action_is_hidden(): void
    {
        [$runId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000', ['last_alive_at' => $this->stamp('2026-10-12 10:00:30')]);

        $activity = $this->progress($runId)['activity'];

        $this->assertNull($activity['last_alive_at'] ?? null, 'a beat from an earlier action is not this action\'s');
        $this->assertSame('running_tool', $activity['kind']);
    }

    #[Test]
    public function for_helper_waits_the_newest_helper_evidence_is_the_last_sign_of_life(): void
    {
        $runId = $this->seedRun($this->userId, ['last_alive_at' => $this->stamp('2026-10-12 10:21:00')]);
        $this->seedStep($runId, 1, 'in_progress', 'model_recorded', ['call_a' => $this->checkpointCall('started', 'delegate_to_helper', 'delegate_to_helper')]);
        $batch = (string) Str::uuid();
        $helperA = $this->seedRun($this->userId, ['last_alive_at' => $this->stamp('2026-10-12 10:24:00'), 'last_progress_at' => $this->stamp('2026-10-12 10:23:00')]);
        $helperB = $this->seedRun($this->userId, ['last_alive_at' => null, 'last_progress_at' => $this->stamp('2026-10-12 10:28:30')]);
        $this->seedDelegation($runId, $this->userId, 'in_progress', $batch, ['started_at' => $this->stamp('2026-10-12 10:20:00'), 'helper_run_id' => $helperA]);
        $this->seedDelegation($runId, $this->userId, 'in_progress', $batch, ['started_at' => $this->stamp('2026-10-12 10:20:10'), 'helper_run_id' => $helperB]);

        $activity = $this->progress($runId)['activity'];

        $this->assertSame('waiting_on_helpers', $activity['kind']);
        $this->assertInstant('2026-10-12 10:28:30', $activity['last_alive_at'] ?? null, 'the newest of the helpers\' last_alive_at and last_progress_at');
    }

    #[Test]
    public function a_running_tool_that_is_a_delegation_reads_the_helpers_liveness(): void
    {
        [$runId, , $callId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000');
        $helper = $this->seedRun($this->userId, ['last_alive_at' => null, 'last_progress_at' => $this->stamp('2026-10-12 10:29:50')]);
        $this->seedDelegation($runId, $this->userId, 'in_progress', (string) Str::uuid(), [
            'batch_id' => null, // a solo delegate_to_helper: not a batch, so the action stays a running tool
            'parent_tool_call_id' => $callId,
            'helper_run_id' => $helper,
            'started_at' => $this->stamp('2026-10-12 10:02:12'),
        ]);

        $activity = $this->progress($runId)['activity'];

        $this->assertSame('running_tool', $activity['kind']);
        $this->assertInstant('2026-10-12 10:29:50', $activity['last_alive_at'] ?? null, 'the helper behind the call is the evidence');
    }

    // ---------------------------------------------------------------
    // activity.silent_since
    // ---------------------------------------------------------------

    #[Test]
    public function a_recent_sign_of_life_leaves_silent_since_null_and_the_state_working(): void
    {
        [$runId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000', ['last_alive_at' => $this->stamp('2026-10-12 10:29:30')]);

        $progress = $this->progress($runId);

        $this->assertArrayHasKey('silent_since', $progress['activity']);
        $this->assertNull($progress['activity']['silent_since']);
        $this->assertSame('working', $progress['state']);
    }

    #[Test]
    public function silence_beyond_the_threshold_is_dated_from_the_last_sign_and_never_changes_the_state(): void
    {
        [$runId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000', ['last_alive_at' => $this->stamp('2026-10-12 10:21:40')]);

        $progress = $this->progress($runId);

        $this->assertInstant('2026-10-12 10:21:40', $progress['activity']['silent_since'] ?? null);
        $this->assertSame('working', $progress['state'], 'silence is not a failure and not an interruption');
    }

    #[Test]
    public function with_no_sign_of_life_silence_is_dated_from_the_start_of_the_action(): void
    {
        [$runId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000');

        $activity = $this->progress($runId)['activity'];

        $this->assertInstant('2026-10-12 10:02:11.120000', $activity['silent_since'] ?? null, 'max(last_alive_at, started_at) with no beat is the start');
    }

    #[Test]
    public function an_old_beat_from_an_earlier_action_does_not_date_the_silence(): void
    {
        [$runId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000', ['last_alive_at' => $this->stamp('2026-10-12 10:00:30')]);

        $activity = $this->progress($runId)['activity'];

        $this->assertInstant('2026-10-12 10:02:11.120000', $activity['silent_since'] ?? null);
    }

    #[Test]
    public function a_model_wait_gets_the_same_silence_rule(): void
    {
        $runId = $this->seedRun($this->userId, ['last_alive_at' => $this->stamp('2026-10-12 10:25:30')]);
        $this->seedStep($runId, 1, 'in_progress', 'open', [], ['started_at' => $this->stamp('2026-10-12 10:25:00')]);

        $activity = $this->progress($runId)['activity'];

        $this->assertSame('waiting_for_model', $activity['kind']);
        $this->assertInstant('2026-10-12 10:25:30', $activity['silent_since'] ?? null);
    }

    // ---------------------------------------------------------------
    // waiting_on
    // ---------------------------------------------------------------

    #[Test]
    public function waiting_on_names_what_the_user_is_asked_for(): void
    {
        $question = $this->seedRun($this->userId, ['resume_state' => 'working']);
        $this->seedQuestion($question, $this->userId, 'pending');

        $stopped = $this->seedRun($this->userId, ['resume_state' => 'working']);
        $this->seedQuestion($stopped, $this->userId, 'stopped');

        $confirmation = $this->seedRun($this->userId, ['resume_state' => 'paused']);

        $ceilingTask = $this->seedRun($this->userId, ['resume_state' => null]);
        $this->seedTask($ceilingTask, $this->userId, 'paused', 200, 200, ['paused_run_id' => $ceilingTask, 'pause_reason' => 'steps']);

        $ceilingQuestion = $this->seedRun($this->userId, ['resume_state' => 'working']);
        $this->seedQuestion($ceilingQuestion, $this->userId, 'pending', ['origin' => 'task_budget']);

        $this->assertSame('question', $this->progress($question)['waiting_on']);
        $this->assertSame('question_stopped', $this->progress($stopped)['waiting_on']);
        $this->assertSame('confirmation', $this->progress($confirmation)['waiting_on']);
        $this->assertSame('budget_ceiling', $this->progress($ceilingTask)['waiting_on']);
        $this->assertSame('budget_ceiling', $this->progress($ceilingQuestion)['waiting_on']);
        foreach ([$question, $stopped, $confirmation, $ceilingTask, $ceilingQuestion] as $runId) {
            $this->assertSame('waiting_on_user', $this->progress($runId)['state']);
        }
    }

    #[Test]
    public function waiting_on_is_null_outside_waiting_on_the_user(): void
    {
        $working = $this->seedRun($this->userId);
        $interrupted = $this->seedRun($this->userId, ['resume_state' => 'interrupted', 'interrupted_at' => $this->stamp('2026-10-12 10:29:00')]);
        $over = $this->seedRun($this->userId, ['end_state' => 'completed', 'resume_state' => null]);

        foreach ([$working, $interrupted, $over] as $runId) {
            $progress = $this->progress($runId);
            $this->assertArrayHasKey('waiting_on', $progress);
            $this->assertNull($progress['waiting_on']);
        }
    }

    // ---------------------------------------------------------------
    // end_detail and ended_at
    // ---------------------------------------------------------------

    #[Test]
    public function end_detail_says_how_a_task_that_is_over_ended(): void
    {
        $byUser = $this->seedRun($this->userId, ['end_state' => 'stopped_early', 'end_reason' => 'cancelled', 'resume_state' => null, 'cancelled_at' => $this->stamp('2026-10-12 10:20:00')]);

        $byEvent = $this->seedRun($this->userId, ['end_state' => 'stopped_early', 'end_reason' => 'The conversation was ended.', 'resume_state' => null]);
        $this->seedEvent($byEvent, 'resume_refused_cancelled', ['cause' => 'conversation_ended']);

        $halted = $this->seedRun($this->userId, ['end_state' => 'stopped_early', 'end_reason' => 'budget', 'resume_state' => null]);
        $this->seedTask($halted, $this->userId, 'halted');

        $concluded = $this->seedRun($this->userId, ['end_state' => 'completed', 'end_reason' => 'concluded', 'resume_state' => null]);
        $this->seedTask($concluded, $this->userId, 'concluded');

        $plain = $this->seedRun($this->userId, ['end_state' => 'completed', 'resume_state' => null]);
        $failed = $this->seedRun($this->userId, ['end_state' => 'failed', 'end_reason' => 'it broke', 'resume_state' => null]);

        $this->assertSame('user_stopped', $this->progress($byUser)['end_detail']);
        $this->assertSame('user_stopped', $this->progress($byEvent)['end_detail']);
        $this->assertSame('budget_stopped', $this->progress($halted)['end_detail']);
        $this->assertSame('budget_concluded', $this->progress($concluded)['end_detail']);

        foreach ([$plain, $failed] as $runId) {
            $progress = $this->progress($runId);
            $this->assertArrayHasKey('end_detail', $progress);
            $this->assertNull($progress['end_detail']);
        }
    }

    #[Test]
    public function end_detail_is_null_while_the_task_is_live(): void
    {
        $progress = $this->progress($this->seedRun($this->userId));

        $this->assertArrayHasKey('end_detail', $progress);
        $this->assertNull($progress['end_detail']);
        $this->assertArrayHasKey('ended_at', $progress);
        $this->assertNull($progress['ended_at']);
    }

    #[Test]
    public function a_task_cancelled_while_still_closing_is_cancelled_with_a_detail(): void
    {
        $byUser = $this->seedRun($this->userId, ['end_state' => 'in_progress', 'cancelled_at' => $this->stamp('2026-10-12 10:30:30')]);
        $halted = $this->seedRun($this->userId, ['end_state' => 'in_progress']);
        $this->seedTask($halted, $this->userId, 'halted');

        $userProgress = $this->progress($byUser);
        $haltedProgress = $this->progress($halted);

        $this->assertSame('cancelled', $userProgress['state']);
        $this->assertSame('user_stopped', $userProgress['end_detail'], 'the run has not closed yet; the detail is still set');
        $this->assertSame('cancelled', $haltedProgress['state']);
        $this->assertSame('budget_stopped', $haltedProgress['end_detail']);
    }

    #[Test]
    public function ended_at_is_the_runs_end(): void
    {
        $runId = $this->seedRun($this->userId, [
            'end_state' => 'completed',
            'resume_state' => null,
            'ended_at' => $this->stamp('2026-10-12 10:10:00'),
            'duration_ms' => 600000,
        ]);

        $this->assertInstant('2026-10-12 10:10:00', $this->progress($runId)['ended_at'] ?? null);
    }

    // ---------------------------------------------------------------
    // What the array never carries
    // ---------------------------------------------------------------

    #[Test]
    public function nothing_in_the_array_is_a_proportion_an_estimate_an_id_or_an_end_reason(): void
    {
        [$running, $stepId, $callId] = $this->runWithStartedCall('2026-10-12 10:02:11.120000', ['last_alive_at' => $this->stamp('2026-10-12 10:21:40')]);
        $failed = $this->seedRun($this->userId, ['end_state' => 'failed', 'end_reason' => 'Provider said: secret-token-9981 rejected', 'resume_state' => null]);
        $stopped = $this->seedRun($this->userId, ['end_state' => 'stopped_early', 'end_reason' => 'cancelled: private-detail-5521', 'resume_state' => null, 'cancelled_at' => $this->stamp('2026-10-12 10:20:00')]);
        $this->seedSequence($running, $this->userId, completed: 2, total: 5);

        foreach ([$running, $failed, $stopped] as $runId) {
            $payload = $this->progress($runId);
            $json = json_encode($payload);
            $this->assertStringNotContainsString('%', $json);
            $this->assertStringNotContainsString($stepId, $json, 'a step id is never shown');
            $this->assertStringNotContainsString($callId, $json, 'a tool-call id is never shown');
            $this->assertStringNotContainsString('secret-token-9981', $json, 'end_reason text is never shown');
            $this->assertStringNotContainsString('private-detail-5521', $json, 'end_reason text is never shown');
            $this->assertDoesNotMatchRegularExpression('/percent|pct|estimate|(^|_)eta(_|$)|remaining_seconds/i', implode(' ', $this->keysOf($payload)));
        }
    }

    /** @return list<string> every key at every depth */
    private function keysOf(array $value): array
    {
        $keys = [];
        foreach ($value as $key => $inner) {
            $keys[] = (string) $key;
            if (is_array($inner)) {
                $keys = array_merge($keys, $this->keysOf($inner));
            }
        }

        return $keys;
    }

    #[Test]
    public function the_existing_keys_keep_their_meaning(): void
    {
        $runId = $this->seedRun($this->userId, ['resume_count' => 1, 'last_progress_at' => $this->stamp('2026-10-12 10:30:41.12')]);
        $this->seedStep($runId, 1, 'completed', 'committed');
        $this->seedStep($runId, 2, 'in_progress', 'open');
        $this->seedTask($runId, $this->userId, 'running', 38, 200);

        $progress = $this->progress($runId);

        foreach (['run_id', 'state', 'activity', 'steps_completed', 'structure', 'remaining', 'allowance', 'started_at', 'elapsed_ms', 'last_progress_at', 'resume_count', 'interrupted_at', 'next_attempt_at'] as $key) {
            $this->assertArrayHasKey($key, $progress);
        }
        $this->assertSame(1, $progress['steps_completed']);
        $this->assertSame(1841120, $progress['elapsed_ms']);
        $this->assertSame('working', $progress['state']);
        $this->assertSame('waiting_for_model', $progress['activity']['kind']);
    }
}
