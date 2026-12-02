<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Contracts\ProgressStatusRequests;
use ClarionApp\LlmClient\Services\TaskProgressText;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * The Refresh control: its owner forces the status message to be redrawn now,
 * through the same claim every emission takes and without disturbing the
 * rate limit, driven through the real emitter on an adapter that records its
 * calls. Anyone else, or a run that does not exist, gets one neutral answer
 * and nothing is sent or edited.
 */
class ProgressStatusRequestsRefreshTest extends TestCase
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

    private function requests(): ProgressStatusRequests
    {
        return app(ProgressStatusRequests::class);
    }

    private function text(): TaskProgressText
    {
        return app(TaskProgressText::class);
    }

    /** A task whose status message has been sent: the clock stands at 60 s. */
    private function runWithStatusMessage(): string
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $this->emit($runId);
        $this->assertCount(1, $this->adapter->sends(), 'precondition: the status message is sent');
        $this->assertCount(0, $this->adapter->edits(), 'precondition: nothing edited yet');

        return $runId;
    }

    #[Test]
    public function the_owner_edits_the_status_message_once_even_inside_the_interval(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(10);
        $before = $this->statusRow($runId);

        $answer = $this->requests()->refresh((string) $this->progressOwner->id, $runId);

        $this->assertSame($this->text()->refreshAcknowledged(), $answer);
        $this->assertCount(1, $this->adapter->edits(), 'the status message is edited once, inside the 60 s interval');
        $this->assertCount(1, $this->adapter->sends(), 'and no second message is sent');
        $this->assertSame($before->message_ref, $this->adapter->edits()[0]['ref'], 'the same message is edited');

        $after = $this->statusRow($runId);
        $this->assertSame($before->last_emitted_at, $after->last_emitted_at, 'the rate limit clock is not moved');
        $this->assertNotNull($after->last_refreshed_at, 'the refresh is recorded');
        $this->assertSame($this->progressStamp(), $after->last_refreshed_at);
        $this->assertNull($after->claim_token, 'the claim is released');
    }

    #[Test]
    public function a_refresh_does_not_delay_the_next_ordinary_edit(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(10);
        $this->requests()->refresh((string) $this->progressOwner->id, $runId);
        $this->assertCount(1, $this->adapter->edits(), 'precondition: the refresh edited');

        // 60 s after the first message the ordinary edit is due, whatever the refresh did.
        $this->advance(50);
        $this->emit($runId);

        $this->assertCount(2, $this->adapter->edits(), 'the ordinary interval still counts from the last ordinary emission');
    }

    #[Test]
    public function a_finalized_task_is_acknowledged_by_naming_how_it_ended_and_nothing_is_edited(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(30);
        $this->finishRun($runId);
        $this->emit($runId);
        $this->assertNotNull($this->statusRow($runId)->finalized_at, 'precondition: the status message is closed');
        $calls = count($this->adapter->calls);

        $answer = $this->requests()->refresh((string) $this->progressOwner->id, $runId);

        $this->assertStringContainsStringIgnoringCase('finished', $answer, 'the acknowledgement names the ending');
        $this->assertNotSame($this->text()->refreshAcknowledged(), $answer);
        $this->assertCount($calls, $this->adapter->calls, 'the closed message is not touched');
    }

    #[Test]
    public function a_task_someone_else_owns_gets_the_neutral_answer_and_no_adapter_call(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(10);
        $calls = count($this->adapter->calls);

        $answer = $this->requests()->refresh((string) Str::uuid(), $runId);

        $this->assertSame($this->text()->refreshNeutral(), $answer);
        $this->assertCount($calls, $this->adapter->calls);
        $this->assertNull($this->statusRow($runId)->last_refreshed_at);
    }

    #[Test]
    public function a_run_that_does_not_exist_gets_the_same_neutral_answer(): void
    {
        $runId = $this->runWithStatusMessage();
        $calls = count($this->adapter->calls);

        $foreign = $this->requests()->refresh((string) Str::uuid(), $runId);
        $absent = $this->requests()->refresh((string) $this->progressOwner->id, (string) Str::uuid());
        $malformed = $this->requests()->refresh((string) $this->progressOwner->id, 'not-a-run-id');

        $this->assertSame($this->text()->refreshNeutral(), $absent);
        $this->assertSame($foreign, $absent, 'a foreign run cannot be told apart from an absent one');
        $this->assertSame($foreign, $malformed);
        $this->assertCount($calls, $this->adapter->calls);
    }

    #[Test]
    public function it_never_throws_when_the_adapter_does(): void
    {
        $runId = $this->runWithStatusMessage();
        $this->advance(10);
        $this->adapter->script(new \RuntimeException('the channel is down'));

        $answer = $this->requests()->refresh((string) $this->progressOwner->id, $runId);

        $this->assertIsString($answer);
        $this->assertNotSame('', $answer);
        $this->assertNull($this->statusRow($runId)->claim_token, 'the claim is not left held by the failure');
    }
}
