<?php

namespace Tests\Feature\Progress;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * Two workers handling the same task's progress at once must not both talk to
 * the channel. The emission claim on the task's status row lets exactly one
 * through, an expired claim is taken over, a change that lands while the
 * holder works is shown by the holder itself, and a holder that lost its claim
 * writes nothing.
 *
 * The competing worker is another run of the job, started from inside the
 * adapter call of the first, so it meets the first's live claim.
 */
class EmitRunProgressClaimTest extends TestCase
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

    #[Test]
    public function a_second_job_that_meets_the_first_inside_its_adapter_call_makes_no_call(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $during = null;
        $this->adapter->onCall = function (string $kind) use ($runId, &$during): void {
            if ($during === null) {
                $during = $this->statusRow($runId);
                $this->emit($runId);
            }
        };

        $this->emit($runId);

        $this->assertCount(1, $this->adapter->calls, 'one worker talked to the channel');
        $this->assertNotNull($during, 'the row exists while the first holds it');
        $this->assertNotNull($during->claim_token, 'and it is claimed');
        $this->assertNotNull($during->claimed_until);
        $row = $this->statusRow($runId);
        $this->assertSame(1, (int) $row->messages_sent);
        $this->assertNull($row->claim_token, 'the outcome write clears the claim');
        $this->assertNull($row->claimed_until);
    }

    #[Test]
    public function a_change_committed_while_the_first_job_holds_the_claim_is_shown_by_that_job(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $paused = false;
        $this->adapter->onCall = function (string $kind) use ($runId, &$paused): void {
            if (!$paused) {
                $paused = true;
                $this->pauseForUser($runId);
                $this->emit($runId);   // the nudge for the pause finds the row claimed
            }
        };

        $this->emit($runId);

        $this->assertSame(['send', 'edit'], array_column($this->adapter->progressCalls(), 'kind'), 'the holder shows the first message and then the change');
        $this->assertSame('waiting_on_user', $this->adapter->lastCall()['presentation']->state);
        $this->assertNull($this->statusRow($runId)->claim_token);
    }

    #[Test]
    public function a_claim_that_has_expired_is_taken_over_and_a_live_one_is_respected(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        // What a worker killed inside its adapter call leaves behind: a row that is claimed and was never completed.
        DB::table('agent_run_status_messages')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $runId, 'conversation_id' => (string) $this->progressConversation->id,
            'channel' => 'telegram', 'mode' => 'edit', 'messages_sent' => 0, 'edits' => 0, 'consecutive_edit_failures' => 0, 'failures' => 0,
            'claim_token' => (string) Str::uuid(), 'claimed_until' => $this->progressStamp(Carbon::now()->addSeconds(60)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->emit($runId);
        $this->assertSame([], $this->adapter->calls, 'the live claim is respected');

        $this->advance(61);
        $this->emit($runId);

        $this->assertCount(1, $this->adapter->sends(), 'the expired claim is taken over');
        $row = $this->statusRow($runId);
        $this->assertSame(1, (int) $row->messages_sent);
        $this->assertNull($row->claim_token);
    }

    #[Test]
    public function a_holder_whose_claim_was_taken_over_does_not_overwrite_the_new_holders_record(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(60);
        $newHolder = (string) Str::uuid();
        $this->adapter->onCall = function () use ($runId, $newHolder): void {
            // Its claim ran out and another worker took the row over, and recorded its own outcome.
            DB::table('agent_run_status_messages')->where('run_id', $runId)->update([
                'claim_token' => $newHolder, 'claimed_until' => $this->progressStamp(Carbon::now()->addSeconds(60)),
                'message_ref' => 'ref-from-the-other-worker', 'messages_sent' => 7,
            ]);
        };

        $this->emit($runId);

        $row = $this->statusRow($runId);
        $this->assertSame($newHolder, $row->claim_token, 'the other holder keeps its claim');
        $this->assertSame('ref-from-the-other-worker', $row->message_ref);
        $this->assertSame(7, (int) $row->messages_sent, 'the late outcome write changed nothing');
    }
}
