<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Jobs\AgentStreamStepJob;
use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Jobs\RunDelegationBatchMemberJob;
use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Providers\AnthropicProvider;
use ClarionApp\LlmClient\Providers\LlamaCppProvider;
use ClarionApp\LlmClient\Providers\OpenAiProvider;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\DelegationService;
use ClarionApp\LlmClient\Services\RunLease;
use ClarionApp\LlmClient\Services\StreamableHttpMcpTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Utils;
use ClarionApp\HttpQueue\HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\HelperResumeJourneys;
use Tests\Integration\Harness\TaskBudgetHelperJourneys;

/**
 * Every place a running action shows a sign of life, one test per site, each
 * reached through the production entry rather than through the helper.
 *
 * The callback that production hangs on a request (the one curl calls about
 * once a second while a transfer is blocked) is captured from the request's
 * own options and run, so a site that forgot to pass it fails here. That it
 * is really called by curl during a blocked transfer is proved by
 * LivenessDuringSlowHttpCallTest.
 *
 * The helper hangs the callback only on a request made while a run is
 * being served (ActionLiveness::during()): with no run on the stack there is
 * nothing to stamp, so the request carries no callback.
 */
class BeatSitesTest extends AssembledSystemTestCase
{
    use HelperResumeJourneys;
    use TaskBudgetHelperJourneys;

    private Agent $root;

    private Agent $helper;

    /** @var list<array{run_id: ?string, callback: bool, stamped: array<string, ?string>}> */
    private array $modelRequests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHelperJourney();
        $this->entryPath = 'sync';
        $this->fixtureWithModel();
        $this->root = $this->agent('root-agent');
        $this->helper = $this->agent('solo-helper');
        $this->assignHelper($this->root, $this->helper);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        Sleep::fake(false);
        $this->tearDownTaskBudgetJourney();
        parent::tearDown();
    }

    private function aliveAt(string $runId): ?Carbon
    {
        $value = DB::table('agent_runs')->where('id', $runId)->value('last_alive_at');

        return $value === null ? null : Carbon::parse((string) $value, 'UTC');
    }

    /**
     * Watch every model request the real provider sends through the scripted
     * transport: whether it carries the progress callback, and what that
     * callback stamps when it is run while the request is on the wire.
     */
    private function watchModelRequests(): void
    {
        $this->transport->handlerStack()->push(Middleware::tap(function ($request, array $options) {
            if (!str_ends_with($request->getUri()->getPath(), '/chat/completions')) {
                return;
            }
            $runId = Context::get('run_id');
            $entry = ['run_id' => $runId === null ? null : (string) $runId, 'callback' => is_callable($options['progress'] ?? null), 'stamped' => []];
            if ($entry['callback']) {
                $options['progress'](0, 0, 0, 0);
            }
            foreach (DB::table('agent_runs')->where('end_state', 'in_progress')->pluck('last_alive_at', 'id') as $id => $stamp) {
                $entry['stamped'][$id] = $stamp === null ? null : (string) $stamp;
            }
            $this->modelRequests[] = $entry;
        }), 'beat_sites');
    }

    // ---------------------------------------------------------------
    // L2 — the synchronous model call
    // ---------------------------------------------------------------

    #[Test]
    public function l2_a_run_s_model_call_carries_the_callback_and_stamps_that_run(): void
    {
        $this->scenario = 'beat_sites_l2_root';
        $conversation = $this->rootConversation('sync', $this->root);
        $this->watchModelRequests();
        $this->script()->finalAnswer('Hello.');

        $this->app->make(AgentLoopService::class)->run($conversation, 'Say hello.');

        $runId = $this->latestRun($conversation)->id;
        $own = array_values(array_filter($this->modelRequests, fn (array $r) => $r['run_id'] === $runId));
        $this->assertNotEmpty($own, 'the run asked the model');
        $this->assertTrue($own[0]['callback'], 'the model request made for a run carries the progress callback');
        $this->assertNotNull($own[0]['stamped'][$runId] ?? null, 'and running it stamps that run');
    }

    #[Test]
    public function l2_with_no_run_the_model_call_is_made_without_the_callback(): void
    {
        $this->scenario = 'beat_sites_l2_no_run';
        config(['llm-client.run_trace.enabled' => false]);
        $conversation = $this->rootConversation('sync', $this->root);
        $this->watchModelRequests();
        $this->script()->finalAnswer('Hello.');

        $this->app->make(AgentLoopService::class)->run($conversation, 'Say hello.');

        $this->assertNotEmpty($this->modelRequests, 'the model was asked');
        foreach ($this->modelRequests as $request) {
            $this->assertNull($request['run_id'], 'precondition: there is no run in Context');
            $this->assertFalse($request['callback'], 'with no run to stamp the request carries no progress callback');
        }
        $this->assertSame(0, DB::table('agent_runs')->count(), 'precondition: no run was recorded');
    }

    #[Test]
    public function l2_a_solo_helper_s_model_call_stamps_the_helper_and_its_parent(): void
    {
        $this->scenario = 'beat_sites_l2_helper';
        $conversation = $this->rootConversation('sync', $this->root);
        $this->watchModelRequests();
        $this->serveHelperTask('Say hello.', null, 'Hello from the helper.');
        $this->script()->toolRequests([$this->delegateCall('call_solo', $this->helper, 'Say hello.')]);
        $this->script()->finalAnswer('The helper said hello.');

        $this->app->make(AgentLoopService::class)->run($conversation, 'Ask the helper to say hello.');

        $parentRunId = $this->latestRun($conversation)->id;
        $helperConversation = Conversation::where('channel', 'agent-delegation')->firstOrFail();
        $helperRunId = $this->runsOfConversation($helperConversation->id)[0]->id;
        $helperRequests = array_values(array_filter($this->modelRequests, fn (array $r) => $r['run_id'] === $helperRunId));
        $this->assertNotEmpty($helperRequests, 'the helper asked the model');
        $this->assertTrue($helperRequests[0]['callback'], 'the helper\'s model request carries the progress callback');
        $this->assertNotNull($helperRequests[0]['stamped'][$helperRunId] ?? null, 'running it stamps the helper\'s run');
        $this->assertNotNull($helperRequests[0]['stamped'][$parentRunId] ?? null, 'and the parent\'s, which waits on it (nested during)');
    }

    // ---------------------------------------------------------------
    // L7 — the join loop of a batch
    // ---------------------------------------------------------------

    private function delegationFor(Conversation $parent, Agent $helper): Delegation
    {
        return Delegation::where('parent_conversation_id', $parent->id)->where('helper_agent_id', $helper->id)->firstOrFail();
    }

    #[Test]
    public function l7_the_join_loop_beats_the_parent_every_interval_from_the_first_iteration(): void
    {
        $this->scenario = 'beat_sites_l7';
        $this->expectInterruptedRun = true;
        Queue::fake([ResumeInterruptedRunJob::class, RunDelegationBatchMemberJob::class]);
        $conversation = $this->rootConversation('sync', $this->root);
        $members = [];
        foreach (['a' => 'Part A.', 'b' => 'Part B.', 'c' => 'Part C.'] as $key => $task) {
            $agent = $this->agent("member-{$key}");
            $this->assignHelper($this->root, $agent);
            $this->serveHelperTask($task, strtoupper($key).' note', strtoupper($key).' done.');
            $members[$key] = ['agent' => $agent, 'task' => $task, 'call' => "call_{$key}"];
        }
        $this->script()->toolRequests(array_map(fn (array $m) => $this->delegateCall($m['call'], $m['agent'], $m['task']), array_values($members)));
        $this->script()->finalAnswer('All three parts are done.');

        // a and c are worked; b's job is never taken, so no member ever resumes.
        $parentRunId = null;
        $started = null;
        $stamps = [];
        $this->atEachJoinPoll(function (int $poll) use (&$parentRunId, &$started, &$stamps, $members, $conversation) {
            $jobs = fn (string $key) => $this->memberJobsFor($this->delegationFor($conversation, $members[$key]['agent'])->id);
            $parentRunId ??= $this->latestRun($conversation)->id;
            $stamps[$poll] = ['at' => now()->copy(), 'alive' => $this->aliveAt($parentRunId)];
            if ($poll === 1) {
                $started = now()->copy();
                $this->workMember($jobs('a')[0]);
                $this->workMember($jobs('c')[0]);
                Carbon::setTestNow(now()->addSeconds(40));
            } elseif ($poll === 2) {
                Carbon::setTestNow(now()->addSeconds(10));
            } elseif ($poll === 3) {
                // Past the deadline the join gave b (anchored at the second iteration, after the forty seconds).
                Carbon::setTestNow(now()->addSeconds((int) config('llm-client.delegation.max_seconds', 120) + DelegationService::JOIN_WAIT_GRACE_SECONDS + 10));
            }
        });

        $this->app->make(AgentLoopService::class)->run($conversation, 'Do the three parts.');
        $this->assertNoListenerFailure();

        $this->assertNotNull($stamps[1]['alive'], 'the parent is stamped on the first iteration of the join, before any member has resumed');
        $this->assertTrue($stamps[1]['alive']->equalTo($started), 'with the time of that iteration');
        $this->assertNotNull($stamps[2]['alive']);
        $this->assertTrue($stamps[2]['alive']->equalTo($started->copy()->addSeconds(40)), 'forty seconds later the next iteration stamps again');
        $this->assertTrue($stamps[3]['alive']->equalTo($stamps[2]['alive']), 'ten seconds after that the stamp is throttled');
    }

    // ---------------------------------------------------------------
    // L4 — an MCP call over Streamable HTTP
    // ---------------------------------------------------------------

    #[Test]
    public function l4_the_streamable_http_mcp_request_carries_the_callback(): void
    {
        $this->scenario = 'beat_sites_l4';
        $runId = $this->leasedRun();
        $seen = null;
        // A fresh client factory: the harness's own fake answers every request first.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request, array $options) use (&$seen, $runId) {
            $progress = $options['progress'] ?? null;
            $seen = ['callback' => is_callable($progress), 'stamped_before' => $this->aliveAt($runId)];
            if (is_callable($progress)) {
                $progress(0, 0, 0, 0);
            }
            $seen['stamped_after'] = $this->aliveAt($runId);

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => []]], 200);
        });

        app(ActionLiveness::class)->during($runId, fn () => (new StreamableHttpMcpTransport('https://mcp.example/rpc'))->callTool('slow_tool', []));

        $this->assertNotNull($seen, 'the MCP request went out');
        $this->assertTrue($seen['callback'], 'the MCP request carries the progress callback');
        $this->assertNull($seen['stamped_before']);
        $this->assertNotNull($seen['stamped_after'], 'and running it while the request is out stamps the run');
    }

    // ---------------------------------------------------------------
    // L5 — the providers' non-streaming request
    // ---------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function providers(): array
    {
        return ['openai' => ['openai'], 'anthropic' => ['anthropic'], 'llama_cpp' => ['llama_cpp']];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('providers')]
    public function l5_a_provider_s_non_streaming_request_carries_the_callback(string $family): void
    {
        $this->scenario = 'beat_sites_l5_'.$family;
        $runId = $this->leasedRun();
        [$class, $type, $url, $body] = match ($family) {
            'openai' => [OpenAiProvider::class, ProviderType::OpenAI, 'https://api.openai.com/v1/chat/completions', ['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hi']]], 'usage' => []]],
            'anthropic' => [AnthropicProvider::class, ProviderType::Anthropic, 'https://api.anthropic.com/v1/messages', ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hi']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
            'llama_cpp' => [LlamaCppProvider::class, ProviderType::LlamaCpp, 'http://llama.example:8080/', ['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hi']]], 'usage' => []]],
        };
        $server = new class($url, $type) extends Server
        {
            public function __construct(string $url, ProviderType $type)
            {
                $this->server_url = $url;
                $this->token = 'sk-test';
                $this->provider_type = $type;
            }
        };
        $seen = null;
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode($body))]));
        $stack->push(Middleware::tap(function ($request, array $options) use (&$seen, $runId) {
            $progress = $options['progress'] ?? null;
            $seen = ['callback' => is_callable($progress)];
            if (is_callable($progress)) {
                $progress(0, 0, 0, 0);
            }
            $seen['stamped'] = $this->aliveAt($runId);
        }));
        $provider = new $class($server, new Client(['handler' => $stack]));

        app(ActionLiveness::class)->during($runId, fn () => $provider->chat([['role' => 'user', 'content' => 'Hello']], [], ['model' => 'test-model']));

        $this->assertNotNull($seen, "{$family}: the provider sent its request");
        $this->assertTrue($seen['callback'], "{$family}: the request carries the progress callback");
        $this->assertNotNull($seen['stamped'], "{$family}: running it while the request is out stamps the run");
    }

    // ---------------------------------------------------------------
    // L6 — chunks of a streamed reply
    // ---------------------------------------------------------------

    #[Test]
    public function l6_the_stream_job_beats_as_chunks_arrive_and_respects_the_throttle(): void
    {
        $this->scenario = 'beat_sites_l6';
        Queue::fake();
        config(['llm-client.resume.enabled' => true, 'llm-client.run_trace.enabled' => true, 'llm-client.progress.liveness_interval_seconds' => 30]);
        $conversationId = (string) Conversation::create(['user_id' => $this->fixture()->user->id, 'title' => 'stream', 'model' => 'gpt-test', 'channel' => 'web', 'is_processing' => true])->id;
        $runId = 'run-stream-1';
        $start = Carbon::parse('2026-10-12 09:00:00', 'UTC');
        Carbon::setTestNow($start);
        DB::table('agent_runs')->insert([
            'id' => $runId, 'kind' => 'interactive', 'user_id' => $this->fixture()->user->id, 'conversation_id' => $conversationId,
            'started_at' => $start->format('Y-m-d H:i:s.u'), 'end_state' => 'in_progress', 'checkpoint_version' => 1,
            'resume_mode' => 'stream', 'resume_driver' => 'root', 'resume_state' => 'working',
            'dispatch_id' => '10000000-0000-0000-0000-000000000001', 'lease_holder' => null,
            'lease_expires_at' => $start->copy()->subSecond()->format('Y-m-d H:i:s.u'), 'consecutive_interruptions' => 0,
        ]);
        DB::table('agent_run_steps')->insert([
            'id' => 'step-stream-1', 'run_id' => $runId, 'position' => 1, 'started_at' => $start->format('Y-m-d H:i:s.u'),
            'end_state' => 'in_progress', 'iteration' => 1, 'checkpoint_state' => 'open',
            'checkpoint' => json_encode(['v' => 1, 'iteration' => 1, 'model' => null, 'calls' => []]),
        ]);
        DB::table('agent_run_actions')->insert([
            'id' => 'action-stream-1', 'run_id' => $runId, 'step_id' => 'step-stream-1', 'action_type' => 'llm_request',
            'target' => 'gpt-test', 'outcome' => 'in_progress', 'started_at' => $start->format('Y-m-d H:i:s.u'),
        ]);

        // A reply that arrives as four chunks. Before each read the test records the run's
        // sign of life, then moves the clock: 0, 10, 25 and 0 seconds before the chunk arrives.
        $chunks = [
            "data: {\"choices\":[{\"delta\":{\"content\":\"One\"},\"finish_reason\":null}]}\n\n",
            "data: {\"choices\":[{\"delta\":{\"content\":\" two\"},\"finish_reason\":null}]}\n\n",
            "data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}]}\n\n",
            "data: [DONE]\n\n",
        ];
        $advance = [0, 10, 25, 0];
        $seenBeforeRead = [];
        $stream = new class($chunks, $advance, function () use ($runId, &$seenBeforeRead) {
            $value = DB::table('agent_runs')->where('id', $runId)->value('last_alive_at');
            $seenBeforeRead[] = $value === null ? null : Carbon::parse((string) $value, 'UTC')->format('H:i:s');
        }) extends Stream
        {
            private int $next = 0;

            public function __construct(private array $chunks, private array $advance, private \Closure $observe)
            {
                parent::__construct(fopen('php://memory', 'r+'));
            }

            public function eof(): bool
            {
                return $this->next >= count($this->chunks);
            }

            public function read($length): string
            {
                ($this->observe)();
                Carbon::setTestNow(Carbon::now()->addSeconds($this->advance[$this->next]));

                return $this->chunks[$this->next++];
            }
        };
        $this->app->instance('llm-client.http_handler', fn ($request, $options) => new FulfilledPromise(new Response(200, ['Content-Type' => 'text/event-stream'], $stream)));

        $request = new HttpRequest();
        $request->setUrl('https://provider.example/v1/chat/completions');
        $request->method = 'POST';
        $request->headers = ['Content-Type' => 'application/json'];
        $request->body = json_encode(['model' => 'gpt-test', 'stream' => true]);
        (new AgentStreamStepJob($request, [
            'conversation_id' => $conversationId, 'iteration' => 1, 'run_id' => $runId, 'step_id' => 'step-stream-1',
            'action_id' => 'action-stream-1', 'dispatch_id' => '10000000-0000-0000-0000-000000000001',
        ]))->handle();

        $this->assertSame(
            [null, '09:00:00', '09:00:00', '09:00:35'],
            $seenBeforeRead,
            'a sign of life after the first chunk, none for the second (inside the interval), and one for the third (35 s later)',
        );
    }

    private function leasedRun(): string
    {
        $runId = (string) \Illuminate\Support\Str::uuid();
        DB::table('agent_runs')->insert([
            'id' => $runId, 'kind' => 'interactive', 'user_id' => $this->fixture()->user->id, 'conversation_id' => $this->fixture()->conversation->id,
            'started_at' => now()->format('Y-m-d H:i:s.u'), 'end_state' => 'in_progress', 'checkpoint_version' => 1,
            'resume_mode' => 'sync', 'resume_driver' => 'root', 'resume_state' => 'working',
            'lease_holder' => app(RunLease::class)->nonce(), 'lease_expires_at' => now()->addMinutes(10)->format('Y-m-d H:i:s.u'),
        ]);

        return $runId;
    }
}
