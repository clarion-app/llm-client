<?php

namespace Tests\Integration;

use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\LlmClient\Services\McpToolRegistry;
use ClarionApp\LlmClient\Services\OperationCache;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\GeneratorConfig;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EffectLedger;
use Tests\Support\ScriptedProvider;

/**
 * A successful execute_operation ends the turn without another model call
 * only when it changed something. After a read (GET) the loop goes on, so
 * the model can answer in words or use what it read for the next call: the
 * list of accounts first, then the transactions of one of them.
 *
 * Before this, a read ended the turn too: the person saw the raw result and
 * the model never got to chain a second call.
 */
class ReadOperationContinuesJourneyTest extends AssembledSystemTestCase
{
    private const READ = ['id' => 'call_read', 'name' => 'execute_operation', 'arguments' => ['operationId' => 'ledger.read']];

    private const WRITE = ['id' => 'call_write', 'name' => 'execute_operation', 'arguments' => ['operationId' => 'ledger.write']];

    private EffectLedger $effectLedger;

    /** Real executor with a fixed token; ledger.read is a GET, ledger.write a POST. */
    private function setupJourney(): void
    {
        // Keep the POST out of the confirmation path so it executes.
        $this->app['config']->set('llm-client.confirm_methods', []);
        $this->app['config']->set('llm-client.api_denylist', []);

        $this->effectLedger = new EffectLedger();
        $this->app->singleton(
            McpToolExecutor::class,
            fn () => new McpToolExecutor($this->app->make(McpToolRegistry::class), null, fn ($user) => 'test-token-'.$user->id),
        );
        $this->app->instance(Generator::class, new class extends Generator
        {
            public function __construct()
            {
            }

            public function __invoke(?GeneratorConfig $config = null): array
            {
                return ['paths' => []];
            }
        });
        (new ScriptedProvider($this->transport, $this->stream))->seedLedgerOperations($this->effectLedger);
    }

    private function lastAssistant(Conversation $conversation): Message
    {
        $message = Message::where('conversation_id', $conversation->id)
            ->where('role', 'assistant')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($message, 'an assistant message exists');

        return $message;
    }

    /** @return list<object> */
    private function runsOf(Conversation $conversation): array
    {
        return DB::table('agent_runs')->where('conversation_id', $conversation->id)->get()->all();
    }

    // ---------------------------------------------------------------
    // Synchronous path
    // ---------------------------------------------------------------

    #[Test]
    public function a_read_is_followed_by_the_models_answer(): void
    {
        $this->scenario = 'read_then_answer_sync';
        $this->entryPath = 'sync';
        $this->setupJourney();
        $conversation = $this->fixture()->build()->conversation;

        $this->script()
            ->toolRequests([self::READ])
            ->finalAnswer('The ledger holds one entry.');

        $result = $this->app->make(AgentLoopService::class)->run($conversation, 'What is in the ledger?');

        $this->assertSame('completed', $result['status']);
        $this->assertSame(1, $this->effectLedger->count('ledger.read'), 'the read ran once');

        $payloads = $this->capturedChatPayloads();
        $this->assertCount(2, $payloads, 'the model is asked again after the read');
        $this->assertTrue($payloads[1]->containsText('ledger.read'), 'the second request carries what the read returned');

        $this->assertSame('The ledger holds one entry.', $this->lastAssistant($conversation)->content);
        $this->assertFalse($this->script()->hasUnconsumedSteps(), 'the scripted answer was used');
    }

    #[Test]
    public function a_read_can_feed_a_second_read_before_the_answer(): void
    {
        $this->scenario = 'read_read_answer_sync';
        $this->entryPath = 'sync';
        $this->setupJourney();
        $conversation = $this->fixture()->build()->conversation;

        $this->script()
            ->toolRequests([self::READ])
            ->toolRequests([['id' => 'call_read_2'] + self::READ])
            ->finalAnswer('The newest entry is from today.');

        $result = $this->app->make(AgentLoopService::class)->run($conversation, 'What is the newest entry?');

        $this->assertSame('completed', $result['status']);
        $this->assertSame(2, $this->effectLedger->count('ledger.read'), 'both reads ran');
        $this->assertCount(3, $this->capturedChatPayloads());
        $this->assertSame('The newest entry is from today.', $this->lastAssistant($conversation)->content);
        $this->assertCount(1, $this->runsOf($conversation), 'the whole chain is one run');
    }

    #[Test]
    public function a_read_resolved_from_the_conversations_operation_cache_continues_too(): void
    {
        $this->scenario = 'cached_read_then_answer_sync';
        $this->entryPath = 'sync';
        $this->setupJourney();
        $conversation = $this->fixture()->build()->conversation;

        // An earlier turn already resolved the operation: execution takes its
        // method from the cache, and so does the decision to go on.
        $this->app->make(OperationCache::class)->put($conversation->id, 'ledger.read', [
            'summary' => 'Read from the ledger (effect-free)',
            'method' => 'get',
            'path' => '/ledger/read',
        ]);

        $this->script()
            ->toolRequests([self::READ])
            ->finalAnswer('Still one entry.');

        $this->app->make(AgentLoopService::class)->run($conversation, 'And now?');

        $this->assertCount(2, $this->capturedChatPayloads());
        $this->assertSame('Still one entry.', $this->lastAssistant($conversation)->content);
    }

    #[Test]
    public function a_write_alone_still_ends_the_turn_without_another_model_call(): void
    {
        $this->scenario = 'write_ends_turn_sync';
        $this->entryPath = 'sync';
        $this->setupJourney();
        $conversation = $this->fixture()->build()->conversation;

        // No final answer is scripted: a second model call would exhaust the
        // script and fail the run.
        $this->script()->toolRequests([self::WRITE]);

        $this->app->make(AgentLoopService::class)->run($conversation, 'Write to the ledger.');

        $this->assertSame(1, $this->effectLedger->count('ledger.write'));
        $this->assertCount(1, $this->capturedChatPayloads(), 'no summary request follows a write');
        $this->assertSame('', (string) $this->lastAssistant($conversation)->content);

        $runs = $this->runsOf($conversation);
        $this->assertCount(1, $runs);
        $this->assertSame('completed', $runs[0]->end_state);
    }

    #[Test]
    public function a_round_mixing_a_write_and_a_read_goes_on(): void
    {
        $this->scenario = 'write_and_read_round_sync';
        $this->entryPath = 'sync';
        $this->setupJourney();
        $conversation = $this->fixture()->build()->conversation;

        $this->script()
            ->toolRequests([self::WRITE, self::READ])
            ->finalAnswer('Written, and the ledger now holds two entries.');

        $this->app->make(AgentLoopService::class)->run($conversation, 'Write, then tell me what is there.');

        $this->assertSame(1, $this->effectLedger->count('ledger.write'));
        $this->assertSame(1, $this->effectLedger->count('ledger.read'));
        $this->assertCount(2, $this->capturedChatPayloads());
        $this->assertSame('Written, and the ledger now holds two entries.', $this->lastAssistant($conversation)->content);
    }

    // ---------------------------------------------------------------
    // Streaming path (the queued step job)
    // ---------------------------------------------------------------

    #[Test]
    public function on_the_streaming_path_a_read_queues_the_next_step_and_the_answer_arrives(): void
    {
        $this->scenario = 'read_then_answer_stream';
        $this->entryPath = 'stream';
        $this->setupJourney();
        $conversation = $this->fixture()->build()->conversation;

        $this->script()
            ->toolRequests([self::READ])
            ->finalAnswer('The ledger holds one entry.');

        $this->app->make(AgentLoopService::class)->start($conversation);

        $stream = $this->stream();
        $stream->extractDispatchedJobs();
        $this->assertCount(1, $stream->capturedRequests());

        $stream->emit($this->buildToolCallSseChunks($this->script()->serve()));
        $stream->finish();

        $this->assertSame(1, $this->effectLedger->count('ledger.read'), 'the read ran');

        $stream->extractDispatchedJobs();
        $this->assertCount(2, $stream->capturedRequests(), 'a second step is queued after the read');
        $this->assertTrue((bool) $conversation->fresh()->is_processing, 'the turn is still in progress');

        $stream->nextSlot();
        $stream->emit($this->buildSseChunks($this->script()->serve()));
        $stream->finish();

        $this->assertSame('The ledger holds one entry.', $this->lastAssistant($conversation)->content);
        $this->assertFalse((bool) $conversation->fresh()->is_processing);
        $this->assertCount(1, $this->runsOf($conversation), 'both steps belong to one run');
    }

    #[Test]
    public function on_the_streaming_path_a_write_alone_still_ends_the_turn(): void
    {
        $this->scenario = 'write_ends_turn_stream';
        $this->entryPath = 'stream';
        $this->setupJourney();
        $conversation = $this->fixture()->build()->conversation;

        $this->script()->toolRequests([self::WRITE]);

        $this->app->make(AgentLoopService::class)->start($conversation);

        $stream = $this->stream();
        $stream->extractDispatchedJobs();
        $stream->emit($this->buildToolCallSseChunks($this->script()->serve()));
        $stream->finish();

        $this->assertSame(1, $this->effectLedger->count('ledger.write'));

        $stream->extractDispatchedJobs();
        $this->assertCount(1, $stream->capturedRequests(), 'no further step is queued after a write');
        $this->assertFalse((bool) $conversation->fresh()->is_processing);

        $runs = $this->runsOf($conversation);
        $this->assertCount(1, $runs);
        $this->assertSame('completed', $runs[0]->end_state);
    }
}
