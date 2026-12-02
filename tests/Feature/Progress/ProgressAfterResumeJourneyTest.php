<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Jobs\AgentStreamStepJob;
use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\ConversationChannelRegistry;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\LlmClient\Services\McpToolRegistry;
use ClarionApp\LlmClient\Services\RunResumer;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\GeneratorConfig;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Support\EffectLedger;
use Tests\Support\InjectedFault;
use Tests\Support\ScriptedProvider;
use Tests\Support\SnapshotFaultInjector;
use Tests\Support\TravelsPastLease;

/**
 * A task that is interrupted and resumed on another worker keeps one status
 * message. The journey starts from real earlier state: a Telegram task begun
 * through `POST agent` whose process ended after its first tool result, a
 * status message sent for it while it ran, then the real detection sweep, the
 * real resume job claiming the run under a new lease holder, and the real
 * final reply. At every step the emission limits continue from the same row:
 * no second first-message, the same message reference, the elapsed time
 * counted from the task's start, and the closing summary says the task was
 * resumed once.
 */
class ProgressAfterResumeJourneyTest extends AssembledSystemTestCase
{
    use TravelsPastLease;

    private const USAGE = [10, 10];

    private EffectLedger $effectLedger;

    private ScriptedProvider $provider;

    private SnapshotFaultInjector $injector;

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function setupJourney(): void
    {
        config(['llm-client.run_trace.enabled' => true, 'llm-client.resume.enabled' => true]);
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
        $this->provider = new ScriptedProvider($this->transport, $this->stream);
        $this->provider->seedLedgerOperations($this->effectLedger);
        $this->app->bind('llm-client.http_handler', fn () => $this->provider->handlerStack());

        $this->injector = new SnapshotFaultInjector();
        $this->app->instance(\ClarionApp\LlmClient\Contracts\FaultInjector::class, $this->injector);
    }

    /** A sync run started through `POST agent` on Telegram whose process ended after its first tool result. */
    private function interruptTelegramRun(Conversation $conversation): string
    {
        $conversation->update(['channel' => 'telegram']);
        $this->script->steps = [];
        $this->script->cursor = 0;
        $this->script()->toolRequests([
            ['id' => 'call_write', 'name' => 'execute_operation', 'arguments' => ['operationId' => 'ledger.write']],
            ['id' => 'call_list', 'name' => 'list_applications', 'arguments' => []],
        ])->usage(...self::USAGE);
        $this->script()->finalAnswer('Done.')->usage(...self::USAGE);

        $this->expectInterruptedRun = true;
        $this->ledger->expect('AgentController:*');
        $this->injector->arm('after_tool_recorded', 1, ['agent_runs', 'agent_run_steps']);
        $response = $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/agent', [
            'message' => 'Write to the ledger.',
            'conversation_id' => $conversation->id,
            'channel' => 'telegram',
        ]);
        $this->assertStringContainsString('Injected fault at after_tool_recorded', (string) $response->getContent(), 'the request\'s process ended after the first tool result');
        $this->injector->restore();

        $run = DB::table('agent_runs')->where('conversation_id', $conversation->id)->orderByDesc('started_at')->first();
        $this->assertNotNull($run, 'precondition: the run exists');
        $this->assertSame('in_progress', $run->end_state);

        return (string) $run->id;
    }

    private function emit(string $runId): void
    {
        dispatch_sync(new EmitRunProgressJob($runId));
    }

    private function statusRows(string $runId)
    {
        return DB::table('agent_run_status_messages')->where('run_id', $runId)->get();
    }

    #[Test]
    public function an_interrupted_and_resumed_task_keeps_one_status_message_and_one_row(): void
    {
        $this->scenario = 'progress_after_resume';
        $this->setupJourney();
        $adapter = new RecordingProgressDelivery('telegram');
        $this->app->make(ConversationChannelRegistry::class)->register($adapter);
        $conversation = $this->fixture()->build()->conversation;

        $runId = $this->interruptTelegramRun($conversation);

        // The task is working for a minute and a half on its first worker: the status message is sent.
        Carbon::setTestNow(Carbon::now()->addSeconds(90));
        $this->emit($runId);
        $this->assertCount(1, $adapter->sends(), 'precondition: the status message was sent');
        $row = $this->statusRows($runId)->first();
        $messageRef = $row->message_ref;
        $rowId = $row->id;
        $this->assertSame('ref-1', $messageRef);

        // The worker is gone; the detection sweep marks the run interrupted and queues its resume.
        $this->travelPastLease($conversation);
        Queue::fake([AgentStreamStepJob::class, ResumeInterruptedRunJob::class]);
        $this->assertSame(0, Artisan::call('llm-client:resume-interrupted-runs'), 'the sweep ran');
        $captured = null;
        Queue::assertPushed(ResumeInterruptedRunJob::class, function ($job) use (&$captured) {
            $captured = $job;

            return true;
        });
        $this->assertNotNull($captured, 'the sweep pushed a resume job');

        $this->emit($runId);
        $interrupted = $adapter->lastCall();
        $this->assertSame('edit', $interrupted['kind'], 'the interruption is shown by editing the same message');
        $this->assertSame($messageRef, $interrupted['ref']);
        $this->assertSame('interrupted', $interrupted['presentation']->state);

        // Another worker resumes it and the task finishes.
        $captured->handle(app(RunResumer::class));
        $run = DB::table('agent_runs')->where('id', $runId)->first();
        $this->assertSame('completed', $run->end_state, 'precondition: the resumed task finished');
        $this->assertSame(1, (int) $run->resume_count);

        $this->emit($runId);

        $this->assertCount(1, $this->statusRows($runId), 'still one row for the task');
        $after = $this->statusRows($runId)->first();
        $this->assertSame($rowId, $after->id);
        $this->assertSame($messageRef, $after->message_ref, 'the same message');
        $this->assertSame(1, (int) $after->messages_sent, 'no new first message after the resume');
        $this->assertCount(1, $adapter->sends(), 'one message in the conversation for the whole task');
        $this->assertNotNull($after->finalized_at);

        $closing = $adapter->lastCall();
        $this->assertSame('edit', $closing['kind']);
        $this->assertSame($messageRef, $closing['ref']);
        $this->assertTrue($closing['presentation']->final);
        $this->assertSame('finished', $closing['presentation']->state);
        $this->assertStringContainsString('resumed once', $closing['text']);
        $this->assertStringContainsString('Took', $closing['text'], 'the total time is measured from the task\'s start');
    }
}
