<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Contracts\ConversationChannelDelivery;
use ClarionApp\LlmClient\Contracts\PresentsProgress;
use ClarionApp\LlmClient\Events\RunUpdated;
use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\ConversationChannelRegistry;
use ClarionApp\LlmClient\Services\RunProgressEmitter;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use ClarionApp\LlmClient\Services\RunTraceQuery;
use ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities;
use ClarionApp\LlmClient\ValueObjects\DeliveryResult;
use ClarionApp\LlmClient\ValueObjects\ProgressDelivery;
use ClarionApp\LlmClient\ValueObjects\ProgressPresentation;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\OperationCatalogue;
use Tests\Integration\Harness\ProviderRetryJourneys;

/**
 * A progress update that cannot be made changes nothing about the work.
 *
 * Two scripted tasks run through the real controllers, agent loop, stream
 * job, checkpoint and emission job, on the synchronous and the streamed
 * path: one with every progress path working, one with a progress path
 * failing the whole way through. The two end in the same state, with the
 * same messages, steps, actions and tool executions. Each failure is
 * injected where it really happens: the channel answers "failed", the
 * channel throws, the queue the nudge pushes to is down, the progress view
 * throws inside the job, the database refuses the sign-of-life write the
 * transfer callback makes, the broadcast of the run's change is down.
 *
 * The emitter writes only its own table: every other table is read in full
 * before and after each emission and must be identical. The job neither
 * rethrows nor is retried, and what it records about a failure is short and
 * free of any bot token, taken from the failure text a real HTTP client
 * produces for a request whose URL carries the token.
 */
class ProgressDeliveryFailureIsolationTest extends AssembledSystemTestCase
{
    use ProviderRetryJourneys;

    private const USAGE = [10, 10];

    private const REPLY = 'All done.';

    public const TOKEN = '7391204558:AAHk3tQ9xZ1mP0vN8cLw2RfYb6DsUe5JgTo';

    /** @var list<string> every table the emitter must leave alone */
    private const PROTECTED_TABLES = ['agent_runs', 'agent_run_steps', 'agent_run_actions', 'messages', 'conversations', 'agent_questions', 'task_budgets'];

    private RecordingProgressDelivery $adapter;

    /** The runs' tool call takes this long, with a sign of life and an emission during it. */
    private bool $emitDuringTheCall = false;

    /** @var list<array{before: array<string, string>, after: array<string, string>}> */
    private array $emissionSnapshots = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRetryJourney();
        config(['llm-client.agent_loop.max_iterations' => 6, 'llm-client.progress.liveness_interval_seconds' => 30]);
        $this->adapter = new RecordingProgressDelivery('telegram');
        $this->app->make(ConversationChannelRegistry::class)->register($this->adapter);

        (new OperationCatalogue())->fakeHostApi([
            '/notes' => function ($request) {
                $this->noteWrites[] = $request->data();
                $this->travelTo(now()->addSeconds(70));
                if ($this->emitDuringTheCall) {
                    // The transfer's progress callback, then the sweep (or the nudge it caused) running the job.
                    app(ActionLiveness::class)->pulse();
                    $runId = (string) AgentRun::query()->latest('started_at')->value('id');
                    $this->emitAndSnapshot($runId);
                }

                return Http::response(['stored' => true], 201, ['Content-Type' => 'application/json']);
            },
        ]);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        try {
            DB::unprepared('DROP TRIGGER IF EXISTS refuse_sign_of_life');
        } catch (\Throwable) {
        }
        $this->tearDownTaskBudgetJourney();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Driving and recording
    // ---------------------------------------------------------------

    /** @return array<string, string> every protected table, in full, as text */
    private function protectedState(): array
    {
        $state = [];
        foreach (self::PROTECTED_TABLES as $table) {
            $state[$table] = json_encode(DB::table($table)->orderBy('id')->get()->all());
        }

        return $state;
    }

    private function emitAndSnapshot(string $runId): void
    {
        $before = $this->protectedState();
        dispatch_sync(new EmitRunProgressJob($runId));
        $this->emissionSnapshots[] = ['before' => $before, 'after' => $this->protectedState()];
    }

    /** A Telegram conversation of the fixture's user (the second one for the same user, when one exists). */
    private function conversationOn(string $path): Conversation
    {
        $first = $this->fixture()->conversation ?? null;
        if ($first === null) {
            $conversation = $this->conversationFor('stream');
            $conversation->update(['channel' => 'telegram']);

            return $conversation->fresh();
        }

        return Conversation::create([
            'user_id' => $first->user_id, 'server_id' => $first->server_id, 'model' => $first->model, 'title' => 'Second', 'channel' => 'telegram',
        ]);
    }

    /** Run one scripted task to its end on the path, and the closing emission after it. */
    private function runTask(string $path, Conversation $conversation): string
    {
        if ($path === 'sync') {
            $this->scriptSteps(1, 1, self::USAGE);
            $this->script()->finalAnswer(self::REPLY)->usage(...self::USAGE);
            $response = $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/agent', [
                'message' => 'Store a note, then tell me when done.', 'channel' => 'telegram', 'conversation_id' => $conversation->id,
            ]);
            $response->assertStatus(200);
            $this->assertSame(self::REPLY, $response->json('content'), 'the task answered');
        } else {
            $this->send('stream', $conversation, 'Store a note, then tell me when done.')->assertStatus(201);
            $this->workUntilRunEnds($conversation);
        }

        $runId = (string) DB::table('agent_runs')->where('conversation_id', $conversation->id)->orderByDesc('started_at')->value('id');
        $this->emitAndSnapshot($runId);

        return $runId;
    }

    /** What the work left behind, with nothing the progress path could be blamed for or that varies by run. */
    private function outcome(Conversation $conversation, int $notes): array
    {
        $run = DB::table('agent_runs')->where('conversation_id', $conversation->id)->first();
        $messages = Message::where('conversation_id', $conversation->id)->get()
            ->map(fn (Message $m) => json_encode([$m->role, $m->content, $m->tool_data['kind'] ?? null, count($m->tool_data['tool_calls'] ?? [])]))->sort()->values()->all();
        $steps = DB::table('agent_run_steps')->where('run_id', $run->id)->orderBy('position')->get()
            ->map(fn ($s) => [(int) $s->position, $s->end_state])->all();
        $actions = DB::table('agent_run_actions')->where('run_id', $run->id)->get()
            ->map(fn ($a) => json_encode([$a->action_type, $a->target, $a->outcome]))->sort()->values()->all();

        return [
            'run' => [$run->end_state, $run->end_reason, (int) $run->step_count],
            'steps' => $steps,
            'actions' => $actions,
            'messages' => $messages,
            'tool executions' => $notes,
            'processing' => (bool) $conversation->fresh()->is_processing,
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function faultsOnBothPaths(): array
    {
        $cases = [];
        foreach (['sync', 'stream'] as $path) {
            foreach (['the channel answers failed', 'the channel throws', 'the queue is down', 'the progress view throws', 'the sign of life cannot be written', 'the broadcast is down', 'the channel fails like a real client'] as $fault) {
                $cases["{$path}: {$fault}"] = [$path, $fault];
            }
        }

        return $cases;
    }

    // ---------------------------------------------------------------
    // The same outcome with and without the failure (SC-010)
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('faultsOnBothPaths')]
    public function a_progress_path_that_fails_the_whole_way_changes_nothing_about_the_work(string $path, string $fault): void
    {
        $this->scenario = 'progress_failure_isolation';
        if ($fault === 'the broadcast is down') {
            // The recorder logs a broadcast that failed as a degradation by design; the work stays on its primary route.
            $this->ledger->expect('RunTraceRecorder:*');
        }
        if ($fault === 'the progress view throws') {
            // A job that fails is logged as a degradation by design; the work itself must stay on its primary route.
            $this->ledger->expect('EmitRunProgressJob:*');
        }
        $this->emitDuringTheCall = true;
        if ($path === 'stream') {
            $this->streamTurns([
                $this->turnChunks('', $this->stepCalls(1), self::USAGE),
                $this->turnChunks(self::REPLY, [], self::USAGE),
                $this->turnChunks('', $this->stepCalls(1), self::USAGE),
                $this->turnChunks(self::REPLY, [], self::USAGE),
            ]);
        }

        // The control: every progress path works.
        $control = $this->conversationOn($path);
        $notesBefore = count($this->noteWrites);
        $controlRunId = $this->runTask($path, $control);
        $controlOutcome = $this->outcome($control, count($this->noteWrites) - $notesBefore);
        $this->assertNotEmpty($this->adapter->progressCalls(), 'precondition: with everything working a status message was sent');
        $this->assertSame('completed', $controlOutcome['run'][0], 'precondition: the control task completed');
        $this->assertNotNull(DB::table('agent_run_status_messages')->where('run_id', $controlRunId)->value('finalized_at'), 'and closed');
        $this->emissionSnapshots = [];

        // The same task with the failure in place.
        $probe = $this->injectFault($fault);
        $faulted = $this->conversationOn($path);
        $notesBefore = count($this->noteWrites);
        $runId = $this->runTask($path, $faulted);
        $faultedOutcome = $this->outcome($faulted, count($this->noteWrites) - $notesBefore);

        $this->assertSame($controlOutcome, $faultedOutcome, "{$fault}: the work ended exactly as it did with progress working");
        $this->assertNotEmpty($this->emissionSnapshots, 'precondition: the emission job ran for the faulted task');
        foreach ($this->emissionSnapshots as $i => $snapshot) {
            $this->assertSame($snapshot['before'], $snapshot['after'], "emission {$i}: the emitter wrote to a table that is not its own");
        }
        $this->assertFaultWasReal($fault, $runId, $probe);
    }

    /** @return array<string, mixed> things the assertion that the fault really happened needs */
    private function injectFault(string $fault): array
    {
        $probe = [];
        switch ($fault) {
            case 'the channel answers failed':
                $this->adapter->script(...array_fill(0, 40, ProgressDelivery::failed('timeout')));
                break;
            case 'the channel throws':
                $this->adapter->script(...array_map(fn ($i) => new \RuntimeException('connection reset by peer'), range(1, 40)));
                break;
            case 'the queue is down':
                $probe['queue'] = $this->useProbeQueue(down: true);
                break;
            case 'the progress view throws':
                // The view works for the first look at a run (is a message due?) and throws once its status row exists.
                $this->app->bind(RunProgressQuery::class, fn () => new class(app(RunTraceQuery::class)) extends RunProgressQuery
                {
                    public function forRun(AgentRun $run): array
                    {
                        if (DB::table('agent_run_status_messages')->where('run_id', $run->id)->exists()) {
                            throw new \RuntimeException('progress view broke');
                        }

                        return parent::forRun($run);
                    }
                });
                break;
            case 'the sign of life cannot be written':
                DB::unprepared("CREATE TRIGGER refuse_sign_of_life BEFORE UPDATE OF last_alive_at ON agent_runs BEGIN SELECT RAISE(ABORT, 'disk I/O error'); END");
                break;
            case 'the broadcast is down':
                Event::listen(RunUpdated::class, function () {
                    throw new \RuntimeException('broadcaster unreachable');
                });
                $probe['queue'] = $this->useProbeQueue(down: false);
                break;
            case 'the channel fails like a real client':
                $real = new class($this->telegramLikeClient()) implements ConversationChannelDelivery, PresentsProgress
                {
                    public function __construct(private Client $client)
                    {
                    }

                    public function channel(): string
                    {
                        return 'telegram';
                    }

                    public function progressCapabilities(): ChannelProgressCapabilities
                    {
                        return new ChannelProgressCapabilities(true, true, 4000);
                    }

                    public function sendProgress(Conversation $conversation, ProgressPresentation $presentation): ProgressDelivery
                    {
                        return $this->call('sendMessage');
                    }

                    public function editProgress(Conversation $conversation, string $messageRef, ProgressPresentation $presentation): ProgressDelivery
                    {
                        return $this->call('editMessageText');
                    }

                    public function deliver(Conversation $conversation, string $text): DeliveryResult
                    {
                        return DeliveryResult::ok();
                    }

                    private function call(string $method): ProgressDelivery
                    {
                        try {
                            $this->client->post('https://api.telegram.org/bot'.ProgressDeliveryFailureIsolationTest::TOKEN.'/'.$method, ['json' => ['text' => 'x']]);
                        } catch (\Throwable $e) {
                            return ProgressDelivery::failed($e->getMessage());
                        }

                        return ProgressDelivery::sent('1');
                    }
                };
                $this->app->make(ConversationChannelRegistry::class)->register($real);
                break;
        }

        return $probe;
    }

    /** A real HTTP client whose every request is answered the way a gateway in front of Telegram answers when it gives up. */
    private function telegramLikeClient(): Client
    {
        $page = '<html><body><h1>502 Bad Gateway</h1>'.str_repeat('upstream timed out ', 300).'</body></html>';
        $answers = [];
        for ($i = 0; $i < 40; $i++) {
            $answers[] = new Response(502, ['Content-Type' => 'text/html'], $page);
        }

        return new Client(['handler' => HandlerStack::create(new MockHandler($answers))]);
    }

    /** A default queue that records the emission jobs pushed to it, or refuses them as a connection that is down would. */
    private function useProbeQueue(bool $down): object
    {
        $probe = new class extends NullQueue
        {
            public bool $down = false;

            /** @var list<string> */
            public array $pushedFor = [];

            public int $refused = 0;

            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof EmitRunProgressJob) {
                    if ($this->down) {
                        $this->refused++;
                        throw new \RuntimeException('Connection refused');
                    }
                    $this->pushedFor[] = $job->runId;
                }

                return null;
            }
        };
        $probe->down = $down;
        // The queue manager behind the recording double that keeps the stream jobs for the harness.
        $manager = Queue::getFacadeRoot()->queue;
        $manager->extend('probe', fn () => new class($probe) implements \Illuminate\Queue\Connectors\ConnectorInterface
        {
            public function __construct(private object $queue)
            {
            }

            public function connect(array $config)
            {
                return $this->queue;
            }
        });
        config(['queue.connections.probe' => ['driver' => 'probe'], 'queue.default' => 'probe']);

        return $probe;
    }

    private function assertFaultWasReal(string $fault, string $runId, array $probe): void
    {
        $row = DB::table('agent_run_status_messages')->where('run_id', $runId)->first();
        switch ($fault) {
            case 'the channel answers failed':
            case 'the channel throws':
            case 'the progress view throws':
            case 'the channel fails like a real client':
                $this->assertNotNull($row, 'the status row exists');
                $this->assertGreaterThan(0, (int) $row->failures, 'the failure is counted on the row');
                $this->assertNotNull($row->last_failure_reason, 'and its reason is recorded');
                $this->assertLessThanOrEqual(512, mb_strlen((string) $row->last_failure_reason), 'the reason fits its column');
                $this->assertDoesNotMatchRegularExpression('/\d{5,}:[A-Za-z0-9_-]{20,}/', (string) $row->last_failure_reason, 'with no bot token in it');
                $this->assertStringNotContainsString('AAHk3tQ9xZ1mP0vN8cLw2RfYb6DsUe5JgTo', (string) $row->last_failure_reason);
                break;
            case 'the queue is down':
                $this->assertGreaterThan(0, $probe['queue']->refused, 'the nudge really met a queue that refused it');
                break;
            case 'the sign of life cannot be written':
                $this->assertNull(DB::table('agent_runs')->where('id', $runId)->value('last_alive_at'), 'the sign of life was really refused by the database');
                break;
            case 'the broadcast is down':
                $this->assertContains($runId, $probe['queue']->pushedFor, 'a broadcast that is down does not stop the nudge (the nudge is not a listener of it)');
                break;
        }
        if ($fault === 'the channel fails like a real client') {
            $this->assertStringContainsString('502', (string) $row->last_failure_reason, 'the reason is the real client\'s own failure text');
        }
    }

    // ---------------------------------------------------------------
    // The job's own behaviour
    // ---------------------------------------------------------------

    #[Test]
    public function the_job_is_not_retried_and_does_not_rethrow_whatever_goes_wrong_inside_it(): void
    {
        $this->ledger->expect('EmitRunProgressJob:*');
        $this->assertSame(1, (new EmitRunProgressJob('any'))->tries, 'a failed progress update is not tried again by the queue');

        $conversation = $this->conversationOn('sync');
        $this->emitDuringTheCall = false;
        $this->scriptSteps(1, 1, self::USAGE);
        $this->script()->finalAnswer(self::REPLY)->usage(...self::USAGE);
        $this->app->bind(RunProgressEmitter::class, fn () => new class extends RunProgressEmitter
        {
            public function __construct()
            {
            }

            public function emit(string $runId, bool $forced = false): ?ProgressDelivery
            {
                throw new \RuntimeException('emitter broke with '.ProgressDeliveryFailureIsolationTest::TOKEN);
            }
        });
        $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/agent', [
            'message' => 'Store a note, then tell me when done.', 'channel' => 'telegram', 'conversation_id' => $conversation->id,
        ])->assertStatus(200);
        $runId = (string) AgentRun::query()->latest('started_at')->value('id');
        DB::table('agent_run_status_messages')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'run_id' => $runId, 'conversation_id' => $conversation->id, 'channel' => 'telegram',
            'mode' => 'edit', 'messages_sent' => 0, 'edits' => 0, 'failures' => 0, 'consecutive_edit_failures' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        dispatch_sync(new EmitRunProgressJob($runId));

        $row = DB::table('agent_run_status_messages')->where('run_id', $runId)->first();
        $this->assertSame(1, (int) $row->failures, 'the failure is recorded once, not retried');
        $this->assertLessThanOrEqual(512, mb_strlen((string) $row->last_failure_reason));
        $this->assertStringNotContainsString(self::TOKEN, (string) $row->last_failure_reason, 'a token an error carried is removed');
        $this->assertStringContainsString('emitter broke', (string) $row->last_failure_reason);
    }

    #[Test]
    public function a_reason_longer_than_the_column_is_cut_before_it_is_stored(): void
    {
        $conversation = $this->conversationOn('sync');
        $this->adapter->script(ProgressDelivery::failed(str_repeat('é', 3000)));
        $this->scriptSteps(1, 1, self::USAGE);
        $this->script()->finalAnswer(self::REPLY)->usage(...self::USAGE);
        $this->emitDuringTheCall = true;
        $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/agent', [
            'message' => 'Store a note, then tell me when done.', 'channel' => 'telegram', 'conversation_id' => $conversation->id,
        ])->assertStatus(200);

        $row = DB::table('agent_run_status_messages')->first();
        $this->assertNotNull($row, 'precondition: the first message was attempted');
        $this->assertSame(512, mb_strlen((string) $row->last_failure_reason), 'cut to the column\'s length');
    }

    #[Test]
    public function a_change_of_the_run_asks_for_a_progress_update_even_when_the_broadcast_throws(): void
    {
        $conversation = $this->conversationOn('sync');
        $runId = (string) app(\ClarionApp\LlmClient\Services\RunTraceRecorder::class)->openRun(
            \ClarionApp\LlmClient\ValueObjects\RunKind::Interactive,
            (string) $conversation->user_id,
            $conversation->id,
        );
        $this->assertNotSame('', $runId, 'precondition: an in-progress run exists');
        $this->ledger->expect('RunTraceRecorder:*');
        Event::listen(RunUpdated::class, function () {
            throw new \RuntimeException('broadcaster unreachable');
        });
        $queue = $this->useProbeQueue(down: false);

        app(\ClarionApp\LlmClient\Services\RunTraceRecorder::class)->announceRunChanged($runId);

        $this->assertSame([$runId], $queue->pushedFor, 'the broadcast failed, and the update was still asked for');
    }

    #[Test]
    public function a_request_for_a_progress_update_never_throws_when_the_queue_is_down(): void
    {
        $conversation = $this->conversationOn('sync');
        $runId = (string) app(\ClarionApp\LlmClient\Services\RunTraceRecorder::class)->openRun(
            \ClarionApp\LlmClient\ValueObjects\RunKind::Interactive,
            (string) $conversation->user_id,
            $conversation->id,
        );
        $queue = $this->useProbeQueue(down: true);

        app(\ClarionApp\LlmClient\Services\RunProgressNudge::class)->nudge($runId);

        $this->assertGreaterThan(0, $queue->refused, 'the nudge really met a queue that refused it, and returned normally');
    }
}
