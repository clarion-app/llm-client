<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Services\ProgressEligibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * Which tasks get a status message: a task a person is waiting on in a
 * messaging conversation, in the conversation the person is in. Not a task
 * shown on the web (it has its own live view), not a helper's run (the task
 * it serves speaks for it), not an unattended run (a scheduled, managed or
 * sequence run has nobody to tell), not a conversation on a channel with
 * nobody registered to deliver to it.
 *
 * The question is asked in two ways: of the eligibility service directly, and
 * of the whole thing, by running the emission job past the quiet period and
 * seeing whether anything is recorded or sent.
 */
class ProgressEligibilityTest extends TestCase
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

    private function conversationFor(string $runId): ?string
    {
        $conversation = app(ProgressEligibility::class)->conversationFor(AgentRun::findOrFail($runId));

        return $conversation === null ? null : (string) $conversation->id;
    }

    #[Test]
    public function an_in_progress_root_run_in_a_messaging_conversation_is_eligible(): void
    {
        $runId = $this->startMessagingRun();

        $this->assertSame((string) $this->progressConversation->id, $this->conversationFor($runId));
    }

    #[Test]
    public function a_messaging_run_opened_with_resume_disabled_is_still_eligible(): void
    {
        // No lease holder and no resume driver: no sign of life will be recorded for it, but it still
        // gets its status message.
        config(['llm-client.resume.enabled' => false]);
        $runId = $this->startMessagingRun(['resume_driver' => null, 'resume_mode' => null, 'resume_state' => null, 'dispatch_id' => null]);

        $this->assertSame((string) $this->progressConversation->id, $this->conversationFor($runId));

        $this->advance(90);
        $this->emit($runId);
        $this->assertCount(1, $this->adapter->progressCalls(), 'the first status message is sent');
    }

    #[Test]
    public function a_run_that_has_ended_is_eligible_only_while_it_has_a_status_row_to_close(): void
    {
        $runId = $this->startMessagingRun();
        $this->finishRun($runId);

        $this->assertNull($this->conversationFor($runId), 'ended with no status message: nothing to do');

        DB::table('agent_run_status_messages')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $runId, 'conversation_id' => (string) $this->progressConversation->id,
            'channel' => 'telegram', 'mode' => 'edit', 'message_ref' => 'ref-1', 'messages_sent' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame((string) $this->progressConversation->id, $this->conversationFor($runId), 'its status message still has to be closed');
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function ineligibleRuns(): array
    {
        return [
            'a web conversation' => ['web', [], 'web'],
            'a helper run' => ['agent-delegation', ['resume_driver' => 'batch_member'], 'helper'],
            'an unattended run' => ['telegram', ['resume_options' => '{"unattended":true}'], 'unattended'],
            'an unattended sequence stage' => ['telegram', ['resume_driver' => 'sequence_stage', 'resume_options' => '{"unattended":true}'], 'unattended'],
            'an unattended managed task' => ['telegram', ['kind' => 'system_initiated', 'resume_options' => '{"unattended":true}'], 'unattended'],
            'a channel nobody delivers on' => ['signal', [], 'unregistered'],
        ];
    }

    #[Test]
    #[DataProvider('ineligibleRuns')]
    public function an_ineligible_run_gets_no_status_message(string $channel, array $run, string $reason): void
    {
        $runId = $this->startMessagingRun($run, $channel);
        if ($reason === 'helper') {
            DB::table('agent_delegations')->insert([
                'id' => (string) Str::uuid(), 'parent_conversation_id' => (string) Str::uuid(), 'helper_agent_id' => (string) Str::uuid(),
                'helper_conversation_id' => (string) $this->progressConversation->id, 'owner_user_id' => (string) $this->progressOwner->id,
                'task' => 'a task', 'depth' => 1, 'status' => 'in_progress', 'helper_run_id' => $runId, 'started_at' => $this->progressStamp(),
            ]);
        }

        $this->assertNull($this->conversationFor($runId));

        $this->advance(300);
        $this->emit($runId);
        $this->assertNull($this->statusRow($runId), 'no row is recorded');
        $this->assertSame([], $this->adapter->calls, 'nothing is sent');
    }

    #[Test]
    public function with_progress_disabled_nothing_is_sent(): void
    {
        config(['llm-client.progress.enabled' => false]);
        $runId = $this->startMessagingRun();

        $this->advance(300);
        $this->emit($runId);

        $this->assertNull($this->statusRow($runId));
        $this->assertSame([], $this->adapter->calls);
    }

    #[Test]
    public function the_reachability_rule_is_the_one_task_notices_use(): void
    {
        // A conversation with no user cannot be reached: the same refusal that stops a task notice.
        $runId = $this->startMessagingRun();
        DB::table('conversations')->where('id', $this->progressConversation->id)->update(['user_id' => null]);

        $this->assertNull($this->conversationFor($runId));
    }
}
