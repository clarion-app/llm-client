<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * The once-a-minute sweep that repairs what a nudge could not do: it pushes
 * the emission job for every task whose first message is due or whose status
 * message is due by its interval, for every status message whose task has
 * ended without being closed, and it closes silently the status rows whose
 * task no longer exists.
 */
class EmitRunProgressCommandTest extends TestCase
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

    /** @return list<string> run ids the sweep pushed the job for */
    private function sweep(): array
    {
        Queue::fake([EmitRunProgressJob::class]);
        $this->assertSame(0, Artisan::call('llm-client:emit-run-progress'), 'the sweep ran');

        return Queue::pushed(EmitRunProgressJob::class)->map(fn (EmitRunProgressJob $job) => $job->runId)->values()->all();
    }

    #[Test]
    public function a_task_past_the_quiet_period_with_no_status_message_is_pushed_and_one_inside_it_is_not(): void
    {
        $quiet = $this->startMessagingRun();
        $this->advance(30);
        $due = $this->startMessagingRun();
        $this->advance(35);   // $quiet is 65 s in, $due is 35 s in

        $pushed = $this->sweep();

        $this->assertContains($quiet, $pushed);
        $this->assertNotContains($due, $pushed);
    }

    #[Test]
    public function a_status_message_is_pushed_only_once_it_is_due_by_its_interval(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $this->emit($runId);
        $this->assertNotNull($this->statusRow($runId), 'precondition: the status message was sent');

        $this->advance(30);
        $this->assertNotContains($runId, $this->sweep(), 'emitted 30 s ago: not due');

        $this->advance(31);
        $this->assertContains($runId, $this->sweep(), 'emitted 61 s ago: due');
    }

    #[Test]
    public function ineligible_runs_are_never_pushed(): void
    {
        $web = $this->startMessagingRun([], 'web');
        $unattended = $this->startMessagingRun(['resume_options' => '{"unattended":true}']);
        $this->advance(600);

        $pushed = $this->sweep();

        $this->assertNotContains($web, $pushed);
        $this->assertNotContains($unattended, $pushed);
    }

    #[Test]
    public function a_status_message_whose_task_ended_without_being_closed_is_pushed_and_a_closed_one_is_not(): void
    {
        $open = $this->startMessagingRun();
        $closed = $this->startMessagingRun();
        $this->advance(60);
        $this->emit($open);
        $this->emit($closed);
        $this->advance(5);
        $this->finishRun($closed);
        $this->emit($closed);   // closes its message
        $this->assertNotNull($this->statusRow($closed)->finalized_at, 'precondition: closed');
        Queue::fake([EmitRunProgressJob::class]);   // the nudge that the close sends is lost
        $this->finishRun($open);
        // What a lost nudge leaves behind: the task is over and the message still says it is working.
        DB::table('agent_run_status_messages')->where('run_id', $open)->update(['claim_token' => null, 'claimed_until' => null]);

        $pushed = $this->sweep();

        $this->assertContains($open, $pushed);
        $this->assertNotContains($closed, $pushed);
    }

    #[Test]
    public function a_status_row_whose_task_is_gone_is_closed_silently(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $this->emit($runId);
        $calls = count($this->adapter->calls);
        DB::table('agent_run_steps')->where('run_id', $runId)->delete();
        DB::table('agent_runs')->where('id', $runId)->delete();

        $pushed = $this->sweep();

        $this->assertNotNull($this->statusRow($runId)->finalized_at, 'the row is finalized');
        $this->assertCount($calls, $this->adapter->calls, 'with no word to the channel');
        $this->assertNotContains($runId, $pushed, 'and there is nothing left to push for');
    }

    /**
     * Deleting a conversation stops its task. A status message already shown
     * in the chat must still be closed (it would otherwise read "working"
     * for ever), and its row must then be left alone by every later sweep.
     */
    #[Test]
    public function a_status_message_whose_conversation_is_deleted_mid_task_is_closed_and_then_left_alone(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $this->emit($runId);
        $ref = $this->statusRow($runId)->message_ref;
        $this->assertNotNull($ref, 'precondition: the status message was sent');

        $this->advance(10);
        $this->actingAs($this->progressOwner, 'api')
            ->deleteJson('/api/clarion-app/llm-client/conversation/'.$this->progressConversation->id)
            ->assertStatus(204);

        // The queue worker runs the job the stop asked for.
        $this->emit($runId);

        $last = $this->adapter->lastCall();
        $this->assertSame('edit', $last['kind'], 'the status message is edited, not left as it was');
        $this->assertSame($ref, $last['ref']);
        $this->assertTrue($last['presentation']->final, 'it is the closing edit');
        $this->assertStringContainsString('Stopped', $last['text']);
        $this->assertNotNull($this->statusRow($runId)->finalized_at, 'the row is closed');

        $this->advance(120);
        $this->assertNotContains($runId, $this->sweep(), 'a closed row is never pushed again');
    }

    #[Test]
    public function the_sweep_is_scheduled_every_minute_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) ($event->command ?? ''), 'llm-client:emit-run-progress'))
            ->values();

        $this->assertCount(1, $events, 'registered once');
        $this->assertSame('* * * * *', (string) $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
    }
}
