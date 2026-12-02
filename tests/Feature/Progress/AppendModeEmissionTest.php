<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\ValueObjects\ProgressDelivery;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingDeliverOnlyDelivery;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * A channel that cannot edit a message, or a status message that can no
 * longer be edited, is kept informed by new messages, sparingly: the first
 * after the quiet period, then at most one per quarter hour and only when
 * something a person would notice changed, one at once for each change of
 * state, and no closing message after the reply.
 *
 * Driven through the emission job, one nudge or sweep a minute, on a task
 * three hours long.
 */
class AppendModeEmissionTest extends TestCase
{
    use EmitsRunProgress;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProgress();
    }

    protected function tearDown(): void
    {
        $this->tearDownProgress();

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // A channel that can only deliver text
    // ---------------------------------------------------------------

    #[Test]
    public function a_three_hour_task_on_a_deliver_only_channel_adds_at_most_thirteen_messages(): void
    {
        $adapter = new RecordingDeliverOnlyDelivery('telegram');
        $this->registerProgressAdapter($adapter);
        $runId = $this->startMessagingRun();

        for ($minute = 1; $minute <= 180; $minute++) {
            $this->advance(60);
            $this->setStepsCompleted($runId, 1 + $minute);
            $this->emit($runId);
        }

        $this->assertLessThanOrEqual(13, count($adapter->deliveries), 'one in the quiet-period, then one per quarter hour at most');
        $this->assertGreaterThanOrEqual(10, count($adapter->deliveries), 'and the changing step count is reported');
        foreach ($adapter->deliveries as $delivery) {
            $this->assertStringStartsWith('Task status', $delivery['text']);
        }
        $row = $this->statusRow($runId);
        $this->assertSame('append', $row->mode, 'an adapter that cannot edit is in append mode from the start');
        $this->assertSame(count($adapter->deliveries), (int) $row->messages_sent);
        $this->assertSame(0, (int) $row->edits);
    }

    #[Test]
    public function with_nothing_changed_for_three_hours_no_message_follows_the_first(): void
    {
        $adapter = new RecordingDeliverOnlyDelivery('telegram');
        $this->registerProgressAdapter($adapter);
        $runId = $this->startMessagingRun();

        // The task is alive throughout: its open model call keeps showing signs of life.
        for ($minute = 1; $minute <= 180; $minute++) {
            $this->advance(60);
            app(ActionLiveness::class)->beat($runId);
            $this->emit($runId);
        }

        $this->assertNotNull(DB::table('agent_runs')->where('id', $runId)->value('last_alive_at'), 'precondition: signs of life were recorded');
        $this->assertCount(1, $adapter->deliveries, 'the elapsed time alone is not news');
    }

    #[Test]
    public function three_hours_without_signs_of_life_add_exactly_one_message_reporting_the_silence(): void
    {
        $adapter = new RecordingDeliverOnlyDelivery('telegram');
        $this->registerProgressAdapter($adapter);
        $runId = $this->startMessagingRun();

        for ($minute = 1; $minute <= 180; $minute++) {
            $this->advance(60);
            $this->emit($runId);
        }

        $this->assertCount(2, $adapter->deliveries, 'the first message, then the one that reports the silence, then nothing more');
        $this->assertStringContainsString('No sign of activity', $adapter->deliveries[1]['text']);
    }

    #[Test]
    public function each_change_of_state_adds_one_message_promptly_and_the_end_adds_none(): void
    {
        $adapter = new RecordingDeliverOnlyDelivery('telegram');
        $this->registerProgressAdapter($adapter);
        $runId = $this->startMessagingRun();
        $this->advance(120);
        $this->emit($runId);
        $this->assertCount(1, $adapter->deliveries);

        $this->advance(20);
        $this->pauseForUser($runId);
        $this->emit($runId);
        $this->assertCount(2, $adapter->deliveries, 'the pause is reported at once, inside the interval');
        $this->assertStringContainsString('Waiting for your answer', $adapter->deliveries[1]['text']);

        $this->advance(20);
        $this->resumeFromPause($runId);
        $this->emit($runId);
        $this->assertCount(3, $adapter->deliveries, 'and so is the resumption');

        $this->advance(60);
        $this->finishRun($runId);
        $this->emit($runId);
        $this->advance(60);
        $this->emit($runId);

        $this->assertCount(3, $adapter->deliveries, 'no closing message follows the reply');
        $this->assertNotNull($this->statusRow($runId)->finalized_at);
    }

    // ---------------------------------------------------------------
    // A channel that can edit, after repeated edit failures
    // ---------------------------------------------------------------

    #[Test]
    public function after_failed_edits_the_same_message_limits_hold_through_the_progress_path_and_the_end_edits_the_last_message(): void
    {
        $adapter = new RecordingProgressDelivery('telegram');
        $this->registerProgressAdapter($adapter);
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $this->emit($runId);
        $adapter->script(ProgressDelivery::failed('timeout'), ProgressDelivery::failed('timeout'), ProgressDelivery::failed('timeout'));
        for ($i = 1; $i <= 3; $i++) {
            $this->advance(60);
            $this->setStepsCompleted($runId, $i * 2);
            $this->emit($runId);
        }
        $this->assertSame('append', $this->statusRow($runId)->mode, 'precondition: switched to append mode');
        $sentAtSwitch = count($adapter->sends());

        for ($minute = 1; $minute <= 180; $minute++) {
            $this->advance(60);
            $this->setStepsCompleted($runId, 10 + $minute);
            $this->emit($runId);
        }

        $this->assertLessThanOrEqual(13, count($adapter->sends()), 'the same message bounds');
        $this->assertGreaterThan($sentAtSwitch, count($adapter->sends()), 'new messages do follow');
        $this->assertSame([], $adapter->delivers(), 'never through plain delivery');
        foreach ($adapter->sends() as $send) {
            $this->assertTrue($send['presentation']->withControl, 'every message is sent silently with the refresh control');
        }

        $lastRef = 'ref-'.count($adapter->sends());
        $messages = count($adapter->sends());
        $this->advance(60);
        $this->finishRun($runId);
        $this->emit($runId);

        $this->assertCount($messages, $adapter->sends(), 'no new message at the end');
        $closing = $adapter->lastCall();
        $this->assertSame('edit', $closing['kind']);
        $this->assertSame($lastRef, $closing['ref'], 'the one closing edit is of the last status message');
        $this->assertTrue($closing['presentation']->final);
        $this->assertNotNull($this->statusRow($runId)->finalized_at);
    }
}
