<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Services\RunCancellation;
use ClarionApp\LlmClient\Services\RunTraceRecorder;
use ClarionApp\LlmClient\ValueObjects\ProgressDelivery;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * Progress emission to a messaging conversation, driven through the queued
 * job the way a worker runs it, on an adapter that records every call.
 *
 * The clock is frozen at 12:00:00 on 2026-12-01 and moved with advance(); the
 * task starts at that moment. Defaults: quiet period 60 s, status message
 * edited at most once per 60 s, new messages in append mode at most once per
 * 900 s.
 */
class EmitRunProgressJobTest extends TestCase
{
    use EmitsRunProgress;

    private RecordingProgressDelivery $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProgress();
        $this->adapter = new RecordingProgressDelivery('telegram');
        $this->registerProgressAdapter($this->adapter);
    }

    protected function tearDown(): void
    {
        $this->tearDownProgress();

        parent::tearDown();
    }

    /** A task whose status message has been sent: the clock stands at 60 s. */
    private function runWithStatusMessage(): string
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $this->emit($runId);
        $this->assertCount(1, $this->adapter->sends(), 'precondition: the status message is sent');

        return $runId;
    }

    private function seconds(array $call): int
    {
        return $call['at']->getTimestamp();
    }

    // ---------------------------------------------------------------
    // The quiet period and the first message
    // ---------------------------------------------------------------

    #[Test]
    public function a_task_that_ends_within_the_quiet_period_shows_nothing_at_all(): void
    {
        $runId = $this->startMessagingRun();

        $this->advance(50);
        $this->emit($runId);
        $this->finishRun($runId);
        $this->emit($runId);
        Artisan::call('llm-client:emit-run-progress');

        $this->assertNull($this->statusRow($runId), 'no row is ever recorded');
        $this->assertSame([], $this->adapter->calls, 'no call is made to the channel');
    }

    #[Test]
    public function the_first_status_message_is_sent_once_the_quiet_period_has_passed(): void
    {
        $runId = $this->startMessagingRun();

        $this->advance(59);
        $this->emit($runId);
        $this->assertSame([], $this->adapter->calls, 'not yet');

        $this->advance(1);
        $this->emit($runId);

        $this->assertCount(1, $this->adapter->progressCalls());
        $call = $this->adapter->sends()[0];
        $this->assertStringStartsWith('Task status', $call['text'], 'it cannot be mistaken for the task\'s reply');
        $this->assertTrue($call['presentation']->withControl, 'the refresh control is attached');
        $this->assertFalse($call['presentation']->final);
        $this->assertSame('working', $call['presentation']->state);
        $this->assertSame($runId, $call['presentation']->runId);
        $this->assertSame(0, $call['transaction_level'], 'the channel is called outside any transaction');
        $this->assertSame([], $this->adapter->delivers(), 'a presenting adapter is never given plain delivery');

        $row = $this->statusRow($runId);
        $this->assertSame('ref-1', $row->message_ref);
        $this->assertSame(1, (int) $row->messages_sent);
        $this->assertSame('edit', $row->mode);
        $this->assertSame('working', $row->last_state);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row->last_signature);
        $this->assertSame((string) $this->progressConversation->id, $row->conversation_id);
        $this->assertSame('telegram', $row->channel);
        $this->assertNull($row->claim_token, 'the claim is released');
        $this->assertNull($row->finalized_at);
    }

    #[Test]
    public function no_first_message_is_sent_while_the_task_waits_on_the_user(): void
    {
        $runId = $this->startMessagingRun();
        $this->pauseForUser($runId);

        $this->advance(300);
        $this->emit($runId);

        $this->assertNull($this->statusRow($runId));
        $this->assertSame([], $this->adapter->calls, 'the question is the message');
    }

    #[Test]
    public function no_first_message_is_sent_for_a_task_that_has_ended_or_is_being_stopped(): void
    {
        $finished = $this->startMessagingRun();
        $this->advance(90);
        $this->finishRun($finished);
        $this->emit($finished);

        $stopping = $this->startMessagingRun();
        $this->advance(90);
        app(RunCancellation::class)->cancelForConversation($this->progressConversation, 'conversation_ended');
        $this->emit($stopping);

        $this->assertNull($this->statusRow($finished));
        $this->assertNull($this->statusRow($stopping));
        $this->assertSame([], $this->adapter->calls);
    }

    // ---------------------------------------------------------------
    // The limits
    // ---------------------------------------------------------------

    #[Test]
    public function a_one_hour_task_of_four_hundred_steps_stays_within_the_emission_limits(): void
    {
        $runId = $this->startMessagingRun();

        // A nudge or sweep every 10 seconds for an hour while the step count keeps moving.
        for ($tick = 1; $tick <= 360; $tick++) {
            $this->advance(10);
            $this->setStepsCompleted($runId, 1 + (int) round($tick * 400 / 360));
            $this->emit($runId);
        }

        $row = $this->statusRow($runId);
        $this->assertLessThanOrEqual(2, (int) $row->messages_sent, 'at most the status message and one replacement');
        $this->assertLessThanOrEqual(60, (int) $row->edits, 'at most one edit a minute, no state change');
        $this->assertGreaterThan(40, (int) $row->edits, 'and the message is kept current');
        $this->assertSame((int) $row->edits, count($this->adapter->edits()));

        $calls = $this->adapter->progressCalls();
        $this->assertGreaterThanOrEqual(60, $this->seconds($calls[0]) - Carbon::parse('2026-12-01 12:00:00', 'UTC')->getTimestamp(), 'nothing before the quiet period');
        for ($i = 1; $i < count($calls); $i++) {
            $this->assertGreaterThanOrEqual(60, $this->seconds($calls[$i]) - $this->seconds($calls[$i - 1]), "calls {$i} and ".($i - 1).' are at least a minute apart');
        }
        $this->assertStringContainsString('steps', $this->adapter->lastCall()['text'], 'the latest text carries the step count');
        $this->assertStringNotContainsString('%', $this->adapter->lastCall()['text']);
    }

    #[Test]
    public function a_message_that_can_no_longer_be_edited_is_replaced_once_and_the_old_one_is_dropped(): void
    {
        $runId = $this->runWithStatusMessage();

        $this->advance(60);
        $this->setStepsCompleted($runId, 5);
        $this->adapter->script(ProgressDelivery::notEditable('the message to edit was not found'));
        $this->emit($runId);

        $calls = $this->adapter->progressCalls();
        $this->assertSame(['send', 'edit', 'send'], array_column($calls, 'kind'), 'one edit attempt, then one replacement');
        $this->assertSame('ref-1', $calls[1]['ref']);
        $row = $this->statusRow($runId);
        $this->assertSame('ref-2', $row->message_ref, 'the old reference is dropped');
        $this->assertSame(2, (int) $row->messages_sent);
        $this->assertSame('edit', $row->mode, 'not editable is not a failure that switches the mode');

        $this->advance(60);
        $this->setStepsCompleted($runId, 9);
        $this->emit($runId);

        $edits = $this->adapter->edits();
        $this->assertCount(2, $edits);
        $this->assertSame('ref-2', $edits[1]['ref'], 'the next edit goes to the new message');
        $this->assertCount(1, array_filter($edits, fn (array $edit) => $edit['ref'] === 'ref-1'), 'the old message is never tried again');
    }

    #[Test]
    public function three_failed_edits_in_a_row_switch_the_task_to_new_messages_for_good(): void
    {
        $runId = $this->runWithStatusMessage();
        $first = Carbon::now();
        $this->adapter->script(ProgressDelivery::failed('timeout'), ProgressDelivery::failed('timeout'), ProgressDelivery::failed('timeout'));

        for ($i = 1; $i <= 3; $i++) {
            $this->advance(60);
            $this->setStepsCompleted($runId, $i * 3);
            $this->emit($runId);
        }

        $row = $this->statusRow($runId);
        $this->assertSame('append', $row->mode);
        $this->assertSame(3, (int) $row->failures);
        $this->assertSame(3, (int) $row->consecutive_edit_failures);
        $this->assertNotNull($row->last_failure_reason);
        $this->assertLessThanOrEqual(512, mb_strlen((string) $row->last_failure_reason));
        $this->assertNotNull($row->last_failure_at);
        $this->assertTrue(Carbon::parse($row->last_emitted_at, 'UTC')->equalTo($first), 'a failed edit does not count as an emission, so the next chance retries');

        // From here on: new messages, sparingly, through the progress path, never back to editing.
        $this->advance(901);
        $this->setStepsCompleted($runId, 40);
        $this->emit($runId);

        $this->assertCount(2, $this->adapter->sends());
        $this->assertSame([], $this->adapter->delivers(), 'the adapter still presents progress: silent, with the control');
        $this->assertTrue($this->adapter->sends()[1]['presentation']->withControl);
        $this->assertSame('append', $this->statusRow($runId)->mode, 'the mode never goes back to edit');
    }

    // ---------------------------------------------------------------
    // The end
    // ---------------------------------------------------------------

    #[Test]
    public function when_the_task_ends_the_status_message_is_edited_once_into_a_final_summary_and_then_left_alone(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(120);
        $this->finishRun($runId);

        $this->emit($runId);

        $this->assertCount(1, $this->adapter->edits(), 'one closing edit');
        $final = $this->adapter->edits()[0];
        $this->assertSame('ref-1', $final['ref']);
        $this->assertTrue($final['presentation']->final);
        $this->assertFalse($final['presentation']->withControl, 'the control is removed');
        $this->assertSame('finished', $final['presentation']->state);
        $this->assertStringStartsWith('Task status', $final['text']);
        $this->assertStringNotContainsString('Now:', $final['text']);
        $this->assertNotNull($this->statusRow($runId)->finalized_at);

        $calls = count($this->adapter->calls);
        for ($i = 0; $i < 20; $i++) {
            $this->advance(60);
            $this->emit($runId);
            Artisan::call('llm-client:emit-run-progress');
        }
        $this->assertCount($calls, $this->adapter->calls, 'no later nudge or sweep touches the channel again');
    }

    /** @return array<string, array{0: string}> */
    public static function closingEditOutcomes(): array
    {
        return ['not editable' => ['not_editable'], 'failed' => ['failed']];
    }

    #[Test]
    #[DataProvider('closingEditOutcomes')]
    public function a_closing_edit_that_cannot_be_made_finalizes_the_task_without_a_new_message(string $outcome): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(120);
        $this->adapter->script($outcome === 'failed' ? ProgressDelivery::failed('timeout') : ProgressDelivery::notEditable('gone'));
        $this->finishRun($runId);

        $this->emit($runId);
        $this->advance(60);
        $this->emit($runId);

        $this->assertCount(1, $this->adapter->sends(), 'the reply that follows is the closing word, not another status message');
        $this->assertCount(1, $this->adapter->edits(), 'and the edit is not retried');
        $row = $this->statusRow($runId);
        $this->assertNotNull($row->finalized_at);
        if ($outcome === 'failed') {
            $this->assertSame(1, (int) $row->failures);
            $this->assertNotNull($row->last_failure_reason);
        }
    }

    #[Test]
    public function a_status_message_sent_as_the_task_ends_is_edited_into_the_final_summary_at_once(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $ended = false;
        $this->adapter->onCall = function (string $kind) use ($runId, &$ended): void {
            if ($kind === 'send' && !$ended) {
                $ended = true;
                $this->finishRun($runId);
            }
        };

        $this->emit($runId);

        $this->assertSame(['send', 'edit'], array_column($this->adapter->progressCalls(), 'kind'));
        $closing = $this->adapter->edits()[0];
        $this->assertSame('ref-1', $closing['ref'], 'the message that was just sent is the one closed');
        $this->assertTrue($closing['presentation']->final);
        $this->assertSame('finished', $closing['presentation']->state);
        $row = $this->statusRow($runId);
        $this->assertNotNull($row->finalized_at);
        $this->assertSame(1, (int) $row->messages_sent);
    }

    #[Test]
    public function a_task_being_stopped_gets_its_closing_edit_then_and_the_close_of_the_run_adds_nothing(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(30);
        app(RunCancellation::class)->cancelForConversation($this->progressConversation, 'conversation_ended');

        $this->emit($runId);

        $this->assertCount(1, $this->adapter->edits());
        $closing = $this->adapter->edits()[0];
        $this->assertTrue($closing['presentation']->final);
        $this->assertSame('cancelled', $closing['presentation']->state);
        $this->assertStringContainsString('Stopped by you', $closing['text']);
        $this->assertNotNull($this->statusRow($runId)->finalized_at);

        $calls = count($this->adapter->calls);
        app(RunTraceRecorder::class)->closeRun($runId, RunEndState::StoppedEarly, 'ended by the user');
        $this->advance(30);
        $this->emit($runId);

        $this->assertCount($calls, $this->adapter->calls, 'the run closing later makes no call');
    }

    // ---------------------------------------------------------------
    // Waiting on the user
    // ---------------------------------------------------------------

    #[Test]
    public function a_task_waiting_on_a_question_is_edited_once_for_the_change_and_not_again_while_it_waits(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(30);
        $this->pauseForUser($runId);

        $this->emit($runId);

        $this->assertCount(1, $this->adapter->edits(), 'the state change is shown');
        $this->assertSame('waiting_on_user', $this->adapter->edits()[0]['presentation']->state);

        $calls = count($this->adapter->calls);
        for ($minute = 1; $minute <= 30; $minute++) {
            $this->advance(60);
            $this->emit($runId);
            Artisan::call('llm-client:emit-run-progress');
        }
        $this->assertCount($calls, $this->adapter->calls, 'thirty idle minutes: nothing, though the elapsed time grew');

        // The late answer: the task is working again, and that is shown, once.
        $this->resumeFromPause($runId);
        $this->emit($runId);

        $this->assertCount($calls + 1, $this->adapter->calls);
        $this->assertSame('working', $this->adapter->lastCall()['presentation']->state);
    }

    // ---------------------------------------------------------------
    // Time inside one run of the job
    // ---------------------------------------------------------------

    #[Test]
    public function one_run_of_the_job_makes_at_most_three_calls_to_the_channel_when_the_task_ends_mid_replacement(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(60);
        $this->setStepsCompleted($runId, 5);
        $before = count($this->adapter->calls);

        // The edit is refused, the replacement is being sent when the task ends.
        $this->adapter->script(ProgressDelivery::notEditable('gone'));
        $ended = false;
        $this->adapter->onCall = function (string $kind) use ($runId, &$ended): void {
            if ($kind === 'send' && !$ended) {
                $ended = true;
                $this->finishRun($runId);
            }
        };

        $this->emit($runId);

        $made = array_slice($this->adapter->progressCalls(), $before);
        $this->assertSame(['edit', 'send', 'edit'], array_column($made, 'kind'), 'refused edit, replacement, closing edit');
        $this->assertLessThanOrEqual(3, count($made));
        $this->assertTrue($made[2]['presentation']->final);
        $this->assertNotNull($this->statusRow($runId)->finalized_at);
    }

    #[Test]
    public function one_run_of_the_job_makes_at_most_three_calls_when_the_state_changes_during_a_replacement(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(60);
        $this->setStepsCompleted($runId, 5);
        $before = count($this->adapter->calls);

        $this->adapter->script(ProgressDelivery::notEditable('gone'));
        $paused = false;
        $this->adapter->onCall = function (string $kind) use ($runId, &$paused): void {
            if ($kind === 'send' && !$paused) {
                $paused = true;
                $this->pauseForUser($runId);
            }
        };

        $this->emit($runId);

        $made = array_slice($this->adapter->progressCalls(), $before);
        $this->assertLessThanOrEqual(3, count($made), 'the bounded repeat stays inside the time the worker allows');
        $this->assertSame(['edit', 'send', 'edit'], array_column($made, 'kind'));
        $this->assertSame('waiting_on_user', $made[2]['presentation']->state, 'the change that happened meanwhile is shown by the repeat');
    }

    #[Test]
    public function a_channel_that_refuses_every_edit_still_costs_at_most_three_calls_in_one_run_of_the_job(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(60);
        $this->setStepsCompleted($runId, 5);
        $before = count($this->adapter->calls);

        // The edit is refused, the replacement is sent while the state changes, and the repeat's edit is refused
        // again: a fourth call (another replacement) must not be made.
        $this->adapter->script(ProgressDelivery::notEditable('gone'), ProgressDelivery::sent('ref-2'), ProgressDelivery::notEditable('gone again'));
        $paused = false;
        $this->adapter->onCall = function (string $kind) use ($runId, &$paused): void {
            if ($kind === 'send' && !$paused) {
                $paused = true;
                $this->pauseForUser($runId);
            }
        };

        $this->emit($runId);

        $made = array_slice($this->adapter->progressCalls(), $before);
        $this->assertSame(['edit', 'send', 'edit'], array_column($made, 'kind'), 'no fourth call is made');
        $this->assertLessThanOrEqual(3, count($made));
    }

    #[Test]
    public function the_job_is_declared_to_fit_its_adapter_calls_and_never_to_pile_up(): void
    {
        $job = new EmitRunProgressJob('0b6b7c5e-3d6f-4c0e-9a55-1c3a3f2b8e77');

        $this->assertSame(45, $job->timeout);
        $this->assertSame(1, $job->tries);
        $this->assertSame(30, $job->uniqueFor);
        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertSame('0b6b7c5e-3d6f-4c0e-9a55-1c3a3f2b8e77', $job->uniqueId());
        $this->assertLessThan((int) config('llm-client.progress.claim_seconds'), $job->timeout, 'a claim never lapses under a live holder');
    }

    #[Test]
    public function the_job_goes_to_the_configured_progress_queue(): void
    {
        config(['llm-client.progress.queue' => 'progress']);
        Queue::fake();

        EmitRunProgressJob::dispatch('0b6b7c5e-3d6f-4c0e-9a55-1c3a3f2b8e77');

        Queue::assertPushedOn('progress', EmitRunProgressJob::class);
    }

    #[Test]
    public function an_adapter_that_throws_is_recorded_as_a_failure_and_never_reaches_the_worker(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $this->adapter->script(new \RuntimeException('the channel fell over'));

        $this->emit($runId);

        $row = $this->statusRow($runId);
        $this->assertNotNull($row, 'the attempt is on record');
        $this->assertGreaterThanOrEqual(1, (int) $row->failures);
        $this->assertNotNull($row->last_failure_reason);
        $this->assertLessThanOrEqual(512, mb_strlen((string) $row->last_failure_reason));
        $this->assertNull($row->claim_token, 'the claim is released');
        $this->assertSame(0, (int) $row->messages_sent);
        $this->assertSame('in_progress', \Illuminate\Support\Facades\DB::table('agent_runs')->where('id', $runId)->value('end_state'), 'the task itself is untouched');
    }
}
