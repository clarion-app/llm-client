<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\ConversationChannelRegistry;
use ClarionApp\LlmClient\ValueObjects\ProgressDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingDeliverOnlyDelivery;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\OperationCatalogue;
use Tests\Integration\Harness\ProviderRetryJourneys;

/**
 * A progress update is never mistaken for, and never takes the place of, a
 * reply, a question or a notice, and never becomes part of the conversation.
 *
 * Real wiring throughout: the controllers, the agent loop, the stream step
 * job, the checkpoint, the emission job, with the model scripted at the HTTP
 * boundary and a recording adapter on the `telegram` channel.
 *
 * On the streamed path a message typed while the task works waits behind it
 * and is picked up when the task ends (by finishing, through the stream
 * handler, or by failing, through the queued-message pickup); progress is
 * emitted around it, and none of it is stored or sent to the model. On the
 * synchronous path the reply of a task that outlasted the caller's wait is
 * pushed after the status message, and what closes the status message (an
 * edit of the message itself, in append mode a single edit of the last one,
 * on a channel that cannot edit nothing) never comes after the reply as a
 * message of its own.
 */
class ProgressNeverHidesReplyTest extends AssembledSystemTestCase
{
    use ProviderRetryJourneys;

    private const USAGE = [10, 10];

    private const REPLY = 'All done.';

    private const MARKER = 'Task status';

    private RecordingProgressDelivery $adapter;

    /** Seconds the task's next tool call takes (the clock moves by this much inside it). */
    private int $takes = 0;

    /** Run the emission job inside that tool call, as the once-a-minute sweep or a nudge would have. */
    private bool $emitDuringTheCall = false;

    /** How many equal parts the call's time is divided into, the emission job running after each. */
    private int $rounds = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRetryJourney();
        config(['llm-client.agent_loop.max_iterations' => 6]);
        $this->useAdapter(new RecordingProgressDelivery('telegram'));

        (new OperationCatalogue())->fakeHostApi([
            '/notes' => function ($request) {
                $this->noteWrites[] = $request->data();
                for ($round = 1; $round <= $this->rounds; $round++) {
                    $this->travelTo(now()->addSeconds(intdiv($this->takes, $this->rounds)));
                    if ($this->emitDuringTheCall) {
                        $runId = AgentRun::query()->latest('started_at')->value('id');
                        dispatch_sync(new EmitRunProgressJob((string) $runId));
                    }
                }

                return Http::response(['stored' => true], 201, ['Content-Type' => 'application/json']);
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

    private function useAdapter(RecordingProgressDelivery|RecordingDeliverOnlyDelivery $adapter): void
    {
        if ($adapter instanceof RecordingProgressDelivery) {
            $this->adapter = $adapter;
        }
        $this->app->make(ConversationChannelRegistry::class)->register($adapter);
    }

    private function emit(string $runId): void
    {
        dispatch_sync(new EmitRunProgressJob($runId));
    }

    private function postAgent(Conversation $conversation, string $content, ?int $wait = null): TestResponse
    {
        $body = ['message' => $content, 'channel' => 'telegram', 'conversation_id' => $conversation->id];
        if ($wait !== null) {
            $body['reply_wait_seconds'] = $wait;
        }

        return $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/agent', $body);
    }

    /** A Telegram conversation whose runs go through the streaming job. */
    private function streamedTelegramConversation(): Conversation
    {
        $conversation = $this->conversationFor('stream');
        $conversation->update(['channel' => 'telegram']);

        return $conversation->fresh();
    }

    /** Nothing in the conversation's record is, or came from, a progress update. */
    private function assertNothingStoredFromProgress(Conversation $conversation): void
    {
        foreach (Message::where('conversation_id', $conversation->id)->get() as $message) {
            $this->assertStringNotContainsString(self::MARKER, (string) $message->content, 'no stored message carries progress text');
            $this->assertStringNotContainsString(self::MARKER, json_encode($message->tool_data), 'nor does any message\'s data');
            $this->assertStringNotContainsStringIgnoringCase('progress', (string) ($message->tool_data['kind'] ?? ''), 'and no message is of a progress kind');
        }
    }

    /** No model request made so far, on either path, carries progress text. */
    private function assertNoModelRequestCarriesProgress(): void
    {
        $payloads = $this->capturedChatPayloads();
        $this->assertNotEmpty($payloads, 'precondition: model requests were captured');
        foreach ($payloads as $payload) {
            $this->assertStringNotContainsString(self::MARKER, json_encode($payload->messages), 'a model request carries progress text');
            $this->assertStringNotContainsString(self::MARKER, (string) $payload->system, 'a model\'s instructions carry progress text');
        }
    }

    private function runCount(Conversation $conversation): int
    {
        return DB::table('agent_runs')->where('conversation_id', $conversation->id)->count();
    }

    // ---------------------------------------------------------------
    // Stream path: a message typed while the task works
    // ---------------------------------------------------------------

    #[Test]
    public function a_message_typed_while_the_stream_task_works_is_still_picked_up_and_progress_does_not_touch_it(): void
    {
        $this->scenario = 'progress_never_hides_reply_stream_finish';
        $conversation = $this->streamedTelegramConversation();

        $this->send('stream', $conversation, 'Store a note, then tell me when done.')->assertStatus(201);
        $this->playTurn(0, '', $this->stepCalls(1), self::USAGE);
        $runId = (string) $this->runRowFor($conversation)->id;
        $this->assertSame('in_progress', $this->runRowFor($conversation)->end_state, 'precondition: the task is working');

        // The final answer is on its way when the user types again: the message waits behind the task, no second run.
        $this->travelTo(now()->addSeconds(5));
        $this->stream()->extractDispatchedJobs()->setCurrentSlot(1);
        $this->stream()->emit($this->turnChunks(self::REPLY, [], self::USAGE));
        $this->travelTo(now()->addSeconds(2));
        $this->send('stream', $conversation, 'Also read it back.')->assertStatus(201);
        $this->assertSame(1, $this->runCount($conversation));

        // Progress is sent after it.
        $this->travelTo(now()->addSeconds(61));
        $this->emit($runId);
        $this->assertCount(1, $this->adapter->sends(), 'the status message was sent after the user typed');

        // The task finishes: the stream handler picks the waiting message up and starts the next run.
        $this->stream()->finish();
        $this->assertSame('completed', $this->runRowFor($conversation)->end_state, 'precondition: the first task finished');
        $this->assertSame(2, $this->runCount($conversation), 'checkForUnprocessedMessages() starts the next run');

        // And progress is edited after it: the status message ends as the final summary.
        $this->emit($runId);
        $closing = $this->adapter->lastCall();
        $this->assertSame('edit', $closing['kind']);
        $this->assertTrue($closing['presentation']->final);

        $typed = Message::where('conversation_id', $conversation->id)->where('role', 'user')->where('content', 'Also read it back.')->get();
        $this->assertCount(1, $typed, 'the typed message is stored once, as the user\'s own');

        $this->assertNothingStoredFromProgress($conversation);
        $this->stream()->extractDispatchedJobs();
        $this->assertGreaterThanOrEqual(3, $this->stream()->turnCount(), 'the next run\'s first model request was built, after the two of the first task');
        $this->assertNoModelRequestCarriesProgress();
    }

    #[Test]
    public function a_message_waiting_behind_a_stream_task_that_fails_is_picked_up_by_the_queued_message_pickup(): void
    {
        $this->scenario = 'progress_never_hides_reply_stream_failure';
        $this->expectInterruptedRun = true;
        $conversation = $this->streamedTelegramConversation();
        $this->streamTurns([$this->turnChunks('', $this->stepCalls(1), self::USAGE)]);
        $this->outage->failRequests(range(2, 30));

        $this->send('stream', $conversation, 'Store a note, then tell me when done.')->assertStatus(201);
        $this->workNextJob();
        $this->workNextJob();
        $runId = (string) $this->runRowFor($conversation)->id;
        $this->assertSame('waiting_provider_retry', $this->runRowFor($conversation)->resume_state, 'precondition: the task waits for the model service');

        $this->send('stream', $conversation, 'Also read it back.')->assertStatus(201);
        $this->assertSame(1, $this->runCount($conversation));

        $this->travelTo(now()->addSeconds(61));
        $this->emit($runId);
        $this->assertCount(1, $this->adapter->sends(), 'the status message was sent while the task waited');

        $this->workUntilRunEnds($conversation);
        $this->assertSame('failed', $this->runRowFor($conversation)->end_state, 'precondition: the task failed');
        $this->assertSame(2, $this->runCount($conversation), 'the message that waited starts the next run');

        $this->emit($runId);
        $closing = $this->adapter->lastCall();
        $this->assertNotNull($closing);
        $this->assertTrue($closing['presentation']?->final ?? false, 'the status message was closed by its own edit');
        $this->assertSame('failed', $closing['presentation']->state);

        $this->assertNothingStoredFromProgress($conversation);
        $this->assertNoModelRequestCarriesProgress();
    }

    // ---------------------------------------------------------------
    // Sync path: the reply and the status message
    // ---------------------------------------------------------------

    private function runLateTask(Conversation $conversation): void
    {
        $this->emitDuringTheCall = true;
        $this->takes = 61;
        $this->scriptSteps(1, 1);
        $this->script()->finalAnswer(self::REPLY);

        $this->postAgent($conversation, 'Store a note, then tell me when done.', 40)->assertJson(['status' => 'delivered_by_channel']);

        // The nudge the task's end sent is worked by the queue (this installation's queue is synchronous, which the nudge never runs inline).
        $this->emit((string) AgentRun::query()->latest('started_at')->value('id'));
    }

    #[Test]
    public function the_reply_is_delivered_after_the_status_message_and_the_status_message_ends_as_the_final_summary(): void
    {
        $conversation = $this->conversationFor('sync');
        $this->runLateTask($conversation);

        $kinds = array_column($this->adapter->calls, 'kind');
        $send = array_search('send', $kinds, true);
        $deliver = array_search('deliver', $kinds, true);
        $this->assertNotFalse($send);
        $this->assertNotFalse($deliver);
        $this->assertLessThan($deliver, $send, 'the reply lands after the status message');
        $this->assertSame(self::REPLY, $this->adapter->calls[$deliver]['text'], 'the reply is delivered as its own message, in its own words');
        $this->assertStringNotContainsString(self::MARKER, $this->adapter->calls[$deliver]['text'], 'and is not mistaken for a status message');

        $row = DB::table('agent_run_status_messages')->first();
        $this->assertNotNull($row->finalized_at, 'the status message is closed');
        $closing = $this->adapter->progressCalls()[array_key_last($this->adapter->progressCalls())];
        $this->assertSame('edit', $closing['kind']);
        $this->assertSame($this->adapter->sends()[0]['conversation_id'], $closing['conversation_id']);
        $this->assertSame('ref-1', $closing['ref'], 'it is the one status message that was edited');
        $this->assertTrue($closing['presentation']->final, 'the status message ends as the final summary');
        $this->assertSame('finished', $closing['presentation']->state);
        $this->assertStringContainsString('Finished', $closing['text']);
        $this->assertCount(1, $this->adapter->sends(), 'no second status message');

        $this->assertNothingStoredFromProgress($conversation);
        $this->assertNoModelRequestCarriesProgress();
    }

    #[Test]
    public function in_append_mode_nothing_follows_the_reply_but_one_edit_of_the_last_status_message_above_it(): void
    {
        // The channel can edit, but its edits keep failing: after three, the row sends new messages instead.
        $this->adapter->script(
            ProgressDelivery::sent('ref-1'),
            ProgressDelivery::failed('timeout'),
            ProgressDelivery::failed('timeout'),
            ProgressDelivery::failed('timeout'),
        );
        $conversation = $this->conversationFor('sync');
        $this->rounds = 4;
        $this->takes = 4 * 62;
        $this->emitDuringTheCall = true;
        $this->scriptSteps(1, 1);
        $this->script()->finalAnswer(self::REPLY);
        $this->postAgent($conversation, 'Store a note, then tell me when done.', 40)->assertJson(['status' => 'delivered_by_channel']);
        $runId = (string) AgentRun::query()->latest('started_at')->value('id');
        $this->assertSame('append', DB::table('agent_run_status_messages')->where('run_id', $runId)->value('mode'), 'precondition: the row switched to append mode');
        $beforeClose = count($this->adapter->calls);

        $this->emit($runId);

        $calls = $this->adapter->calls;
        $deliver = array_search('deliver', array_column($calls, 'kind'), true);
        $this->assertNotFalse($deliver, 'precondition: the reply was delivered');
        $closing = array_slice($calls, $beforeClose);
        $this->assertCount(1, $closing, 'the only closing action is one call');
        $this->assertSame('edit', $closing[0]['kind'], 'it is an edit, not a message');
        $this->assertTrue($closing[0]['presentation']->final);
        $this->assertSame('ref-1', $closing[0]['ref'], 'of the status message that was sent (the one that stays above the reply)');
        $this->assertLessThan($deliver, array_search('send', array_column($calls, 'kind'), true), 'a message that is only edited stays where it was sent, above the reply');
        $this->assertSame([self::REPLY], array_column($this->adapter->delivers(), 'text'), 'the reply is the only plain delivery');
        $this->assertSame([], array_values(array_filter(array_slice($calls, $deliver + 1), fn ($call) => $call['kind'] !== 'edit')), 'no message of any kind is sent after the reply');
        $this->assertNotNull(DB::table('agent_run_status_messages')->where('run_id', $runId)->value('finalized_at'));
    }

    #[Test]
    public function on_a_channel_that_can_only_deliver_text_no_closing_message_follows_the_reply(): void
    {
        $adapter = new RecordingDeliverOnlyDelivery('telegram');
        $this->useAdapter($adapter);
        $conversation = $this->conversationFor('sync');
        $this->runLateTask($conversation);

        $this->assertNotEmpty($adapter->deliveries, 'precondition: the status was delivered');
        $texts = array_column($adapter->deliveries, 'text');
        $this->assertSame(self::REPLY, $texts[array_key_last($texts)], 'the reply is the last thing the conversation received');
        $this->assertSame(1, count(array_filter($texts, fn ($t) => $t === self::REPLY)), 'once');
        foreach (array_slice($texts, 0, -1) as $text) {
            $this->assertStringStartsWith(self::MARKER, $text, 'everything before the reply is a status message');
        }
        $this->assertNotNull(DB::table('agent_run_status_messages')->first()->finalized_at);
    }
}
