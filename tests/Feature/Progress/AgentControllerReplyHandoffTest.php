<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\AgentQuestion;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\OperationCatalogue;
use Tests\Integration\Harness\ProviderRetryJourneys;

/**
 * The reply of a task that outlived the caller's wait.
 *
 * A caller of POST agent may say how long it will wait (`reply_wait_seconds`).
 * A reply produced after that is pushed through the conversation's channel
 * instead, once, after the task's status message, and the response says so
 * (`delivered_by_channel`) so a caller that is still listening sends nothing
 * more. A reply produced in time is returned exactly as before. A question,
 * a provider-retry notice, a provider-unavailable report and a blank reply
 * already have their own path (or nothing to say): nothing is pushed for them.
 * Without the field nothing changes at all.
 *
 * Real wiring throughout — the controller, the agent loop, the question
 * service, the checkpoint and the emission job — with the model scripted at
 * the HTTP boundary and a recording adapter on the `telegram` channel. The
 * clock is moved inside the task's first tool call, the way a long action
 * would pass the time.
 */
class AgentControllerReplyHandoffTest extends AssembledSystemTestCase
{
    use ProviderRetryJourneys;

    private const WAIT = 40;

    private const REPLY = 'All done.';

    private RecordingProgressDelivery $adapter;

    /** Seconds the task's next tool call takes (the clock moves by this much inside it). */
    private int $takes = 0;

    /** Run the emission job inside that tool call, as the once-a-minute sweep or a nudge would have. */
    private bool $emitDuringTheCall = false;

    /** The model service fails this many times on the calls that follow the tool call. */
    private int $failModelCallsAfterTheTool = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRetryJourney();
        config(['llm-client.agent_loop.max_iterations' => 6]);
        $this->adapter = new RecordingProgressDelivery('telegram');
        $this->app->make(\ClarionApp\LlmClient\Services\ConversationChannelRegistry::class)->register($this->adapter);

        (new OperationCatalogue())->fakeHostApi([
            '/notes' => function ($request) {
                $this->noteWrites[] = $request->data();
                $this->travelTo(now()->addSeconds($this->takes));
                if ($this->failModelCallsAfterTheTool > 0) {
                    $this->outage->failNext($this->failModelCallsAfterTheTool);
                }
                if ($this->emitDuringTheCall) {
                    $runId = AgentRun::query()->latest('started_at')->value('id');
                    dispatch_sync(new EmitRunProgressJob((string) $runId));
                }

                return \Illuminate\Support\Facades\Http::response(['stored' => true], 201, ['Content-Type' => 'application/json']);
            },
        ]);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        $this->tearDownTaskBudgetJourney();
        parent::tearDown();
    }

    /** POST agent, optionally saying how long the caller will wait. */
    private function postAgent(Conversation $conversation, string $content, ?int $wait): TestResponse
    {
        $body = ['message' => $content, 'channel' => 'telegram', 'conversation_id' => $conversation->id];
        if ($wait !== null) {
            $body['reply_wait_seconds'] = $wait;
        }

        return $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/agent', $body);
    }

    /** A second conversation of the same user on Telegram (the fixture builds only one user). */
    private function secondConversation(): Conversation
    {
        $first = $this->fixture()->conversation;

        return Conversation::create([
            'user_id' => $first->user_id, 'server_id' => $first->server_id, 'model' => $first->model, 'title' => 'Second', 'channel' => 'telegram',
        ]);
    }

    /** One tool step that takes `$seconds`, then the answer. */
    private function scriptAnswerAfter(int $seconds, string $reply = self::REPLY): void
    {
        $this->takes = $seconds;
        $this->scriptSteps(1, 1);
        $this->script()->finalAnswer($reply);
    }

    /** One tool step that takes `$seconds`; the model service then fails, so no answer is ever scripted. */
    private function scriptToolStepOnly(int $seconds): void
    {
        $this->takes = $seconds;
        $this->scriptSteps(1, 1);
    }

    /** @return list<string> the texts the adapter was asked to deliver, in order */
    private function delivered(): array
    {
        return array_map(fn (array $call) => (string) $call['text'], $this->adapter->delivers());
    }

    /** @return list<array{0: string, 1: string}> role and content of the conversation's stored messages, oldest first */
    private function stored(Conversation $conversation): array
    {
        return Message::where('conversation_id', $conversation->id)->orderBy('created_at')->orderBy('id')->get(['role', 'content'])
            ->map(fn ($m) => [(string) $m->role, (string) $m->content])->all();
    }

    private function askScript(int $secondsFirst): void
    {
        $this->takes = $secondsFirst;
        $this->scriptSteps(1, 1);
        $this->script()->toolRequest('ask_user', ['question' => 'Which file?', 'choices' => ['a.txt', 'b.txt']]);
    }

    // ---------------------------------------------------------------
    // In time, and after
    // ---------------------------------------------------------------

    #[Test]
    public function a_reply_that_is_ready_in_time_is_returned_as_before_and_nothing_is_pushed(): void
    {
        $conversation = $this->conversationFor('sync');
        $this->scriptAnswerAfter(10);

        $response = $this->postAgent($conversation, 'Store a note, then tell me when done.', self::WAIT);

        $response->assertStatus(200);
        $this->assertSame('completed', $response->json('status'));
        $this->assertSame(self::REPLY, $response->json('content'));
        $this->assertNotNull($response->json('message_id'));
        $this->assertSame([], $this->delivered(), 'nothing is pushed through the channel');
    }

    #[Test]
    public function a_reply_that_comes_after_the_wait_is_delivered_once_through_the_channel_after_the_status_message(): void
    {
        $conversation = $this->conversationFor('sync');
        $this->emitDuringTheCall = true;
        $this->scriptAnswerAfter(61);

        $response = $this->postAgent($conversation, 'Store a note, then tell me when done.', self::WAIT);

        $response->assertStatus(200);
        $response->assertJson(['status' => 'delivered_by_channel', 'content' => '', 'conversation_id' => $conversation->id]);
        $this->assertSame([self::REPLY], $this->delivered(), 'the reply is delivered exactly once');

        $this->assertCount(1, $this->adapter->sends(), 'precondition: the run had a status message');
        $kinds = array_column($this->adapter->calls, 'kind');
        $send = array_search('send', $kinds, true);
        $deliver = array_search('deliver', $kinds, true);
        $this->assertNotFalse($send);
        $this->assertNotFalse($deliver);
        $this->assertLessThan($deliver, $send, 'the reply lands after the status message');
    }

    #[Test]
    public function the_stored_messages_are_the_same_whether_the_reply_was_returned_or_pushed(): void
    {
        $inTime = $this->conversationFor('sync');
        $this->scriptAnswerAfter(10);
        $this->postAgent($inTime, 'Store a note, then tell me when done.', self::WAIT)->assertJson(['status' => 'completed']);

        $late = $this->secondConversation();
        $this->scriptAnswerAfter(61);
        $this->postAgent($late, 'Store a note, then tell me when done.', self::WAIT)->assertJson(['status' => 'delivered_by_channel']);

        $this->assertSame($this->stored($inTime), $this->stored($late), 'the same rows however the reply travelled');
        $this->assertContains(['assistant', self::REPLY], $this->stored($late), 'the reply is a stored message');
    }

    #[Test]
    public function without_the_field_a_late_reply_is_returned_and_nothing_is_pushed(): void
    {
        $conversation = $this->conversationFor('sync');
        $this->emitDuringTheCall = true;
        $this->scriptAnswerAfter(300);

        $response = $this->postAgent($conversation, 'Store a note, then tell me when done.', null);

        $response->assertStatus(200);
        $this->assertSame('completed', $response->json('status'));
        $this->assertSame(self::REPLY, $response->json('content'));
        $this->assertSame([], $this->delivered(), 'no push without a stated wait');
    }

    // ---------------------------------------------------------------
    // Replies that already have their own path
    // ---------------------------------------------------------------

    #[Test]
    public function a_question_already_asked_is_not_pushed_again(): void
    {
        $asked = $this->conversationFor('sync');
        $this->askScript(10);
        $baseline = $this->postAgent($asked, 'Store a note, then ask me.', null);
        $baseline->assertStatus(202);
        $baselineDeliveries = count($this->delivered());
        $this->assertGreaterThan(0, $baselineDeliveries, 'precondition: the question was delivered by its own path');

        $late = $this->secondConversation();
        $this->askScript(61);
        $response = $this->postAgent($late, 'Store a note, then ask me.', self::WAIT);

        $response->assertStatus(202);
        $this->assertSame('awaiting_user', $response->json('status'), 'the answer stays what it was');
        $this->assertCount($baselineDeliveries * 2, $this->delivered(), 'only the question, delivered once for each conversation');
    }

    #[Test]
    public function a_provider_retry_notice_already_posted_is_not_pushed_again(): void
    {
        $this->expectInterruptedRun = true;
        $baseline = $this->conversationFor('sync');
        $this->scriptToolStepOnly(10);
        $this->failModelCallsAfterTheTool = 2;
        $first = $this->postAgent($baseline, 'Store a note, then tell me when done.', null);
        $first->assertStatus(202);
        $this->assertSame('continuing', $first->json('status'));
        $baselineDeliveries = count($this->delivered());

        $late = $this->secondConversation();
        $this->scriptToolStepOnly(61);
        $response = $this->postAgent($late, 'Store a note, then tell me when done.', self::WAIT);

        $response->assertStatus(202);
        $this->assertSame('continuing', $response->json('status'));
        $this->assertCount($baselineDeliveries * 2, $this->delivered(), 'nothing is pushed for the retry beyond what the notice path delivers');
        $this->assertNotContains(self::REPLY, $this->delivered());
    }

    #[Test]
    public function a_retry_notice_is_not_pushed_even_when_the_caller_has_stopped_waiting(): void
    {
        $this->expectInterruptedRun = true;
        $conversation = $this->conversationFor('sync');
        $this->scriptToolStepOnly(61);
        $this->failModelCallsAfterTheTool = 2;

        $response = $this->postAgent($conversation, 'Store a note, then tell me when done.', self::WAIT);

        $this->assertNotEmpty($this->noteWrites, 'precondition: the tool call ran, so the clock moved past the wait');
        $response->assertStatus(202);
        $this->assertSame('continuing', $response->json('status'), 'the notice stays what it was; it is not claimed as a pushed reply');
        $this->assertNotSame('', trim((string) $response->json('content')), 'precondition: the notice has words, so only its status keeps it from being pushed');
    }

    #[Test]
    public function a_provider_unavailable_report_is_not_pushed_again(): void
    {
        $this->expectInterruptedRun = true;
        config(['llm-client.resume.provider_retry.delays_seconds' => []]);
        $baseline = $this->conversationFor('sync');
        $this->scriptToolStepOnly(10);
        $this->failModelCallsAfterTheTool = 1;
        $first = $this->postAgent($baseline, 'Store a note, then tell me when done.', null);
        $this->assertSame('provider_unavailable', $first->json('code'), 'precondition: the retries are exhausted at once');
        $baselineDeliveries = count($this->delivered());

        $late = $this->secondConversation();
        $this->scriptToolStepOnly(61);
        $response = $this->postAgent($late, 'Store a note, then tell me when done.', self::WAIT);

        $this->assertSame('provider_unavailable', $response->json('code'));
        $this->assertNotSame('delivered_by_channel', $response->json('status'));
        $this->assertCount($baselineDeliveries * 2, $this->delivered(), 'the report is delivered by its own path only');
    }

    #[Test]
    public function a_blank_reply_is_not_pushed(): void
    {
        $conversation = $this->conversationFor('sync');
        $this->emitDuringTheCall = true;
        $this->scriptAnswerAfter(61, '   ');

        $response = $this->postAgent($conversation, 'Store a note, then tell me when done.', self::WAIT);

        $this->assertSame([], $this->delivered(), 'there is nothing to say');
        $this->assertNotSame('delivered_by_channel', $response->json('status'), 'nothing was delivered, so nothing is claimed delivered');
    }

    // ---------------------------------------------------------------
    // The answered-question path
    // ---------------------------------------------------------------

    #[Test]
    public function a_task_resumed_by_an_answer_that_outlives_the_wait_pushes_its_reply_once(): void
    {
        $conversation = $this->conversationFor('sync');
        $this->askScript(10);
        $this->postAgent($conversation, 'Store a note, then ask me.', null)->assertStatus(202);
        $question = AgentQuestion::where('conversation_id', $conversation->id)->firstOrFail();
        $before = $this->delivered();

        $this->takes = 61;
        $this->scriptSteps(2, 2);
        $this->script()->finalAnswer(self::REPLY);
        $response = $this->postAgent($conversation, '1', self::WAIT);

        $response->assertStatus(200);
        $response->assertJson(['status' => 'delivered_by_channel', 'content' => '', 'conversation_id' => $conversation->id]);
        $this->assertSame([...$before, self::REPLY], $this->delivered(), 'the reply is delivered exactly once');
        $this->assertSame('answered', $question->fresh()->state->value ?? (string) $question->fresh()->state);
    }

    #[Test]
    public function a_task_resumed_by_an_answer_that_finishes_in_time_returns_its_reply(): void
    {
        $conversation = $this->conversationFor('sync');
        $this->askScript(10);
        $this->postAgent($conversation, 'Store a note, then ask me.', null)->assertStatus(202);
        $before = $this->delivered();

        $this->takes = 5;
        $this->scriptSteps(2, 2);
        $this->script()->finalAnswer(self::REPLY);
        $response = $this->postAgent($conversation, '1', self::WAIT);

        $response->assertStatus(200);
        $this->assertSame('completed', $response->json('status'));
        $this->assertSame(self::REPLY, $response->json('content'));
        $this->assertSame($before, $this->delivered());
    }

    // ---------------------------------------------------------------
    // The field itself
    // ---------------------------------------------------------------

    #[Test]
    public function the_wait_must_be_a_whole_number_of_seconds_from_1_to_600(): void
    {
        $conversation = $this->conversationFor('sync');

        foreach ([0, -5, 601, 100000, 'soon', 1.5, [40]] as $bad) {
            $response = $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/agent', [
                'message' => 'hello', 'channel' => 'telegram', 'conversation_id' => $conversation->id, 'reply_wait_seconds' => $bad,
            ]);
            $response->assertStatus(422);
            $response->assertJsonValidationErrors(['reply_wait_seconds']);
        }
        $this->assertSame(0, DB::table('messages')->where('conversation_id', $conversation->id)->count(), 'a refused request ran nothing');

        foreach ([1, 600] as $good) {
            $this->takes = 0;
            $this->scriptSteps(1, 1);
            $this->script()->finalAnswer(self::REPLY);
            $this->postAgent($conversation, 'Store a note.', $good)->assertStatus(200)->assertJson(['status' => 'completed']);
        }
    }
}
