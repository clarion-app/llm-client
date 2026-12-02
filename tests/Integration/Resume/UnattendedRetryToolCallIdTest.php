<?php

namespace Tests\Integration\Resume;

use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\AgentService;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\GeneratorConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\InterruptedRunJourneys;
use Tests\Integration\Harness\OperationCatalogue;

/**
 * Every attempt of an unattended operation that is retried is recorded as an
 * action of its own, and each of them names the tool call it belongs to, so
 * the run's record can tell which call an attempt was for.
 *
 * The run is a real unattended run (the scheduler's entry), its operation is
 * served by the host API fake and fails twice with a transient error before
 * it succeeds.
 */
class UnattendedRetryToolCallIdTest extends AssembledSystemTestCase
{
    use InterruptedRunJourneys;

    #[Test]
    public function an_unattended_operation_retried_twice_names_its_call_on_every_attempt(): void
    {
        $this->scenario = 'unattended_retry_tool_call_id';
        config(['llm-client.agent_loop.max_iterations' => 4]);
        $this->setupLedgerJourney();
        $conversation = $this->syncConversation();

        // An unattended run needs an agent definition that permits the operation, and the operation in the catalogue.
        $this->app->instance(Generator::class, new class extends Generator
        {
            public function __construct()
            {
            }

            public function __invoke(?GeneratorConfig $config = null): array
            {
                return ['paths' => ['/ledger/write' => ['post' => ['operationId' => 'ledger.write', 'summary' => 'Write to the ledger (effectful)']]]];
            }
        });
        $agent = app(AgentService::class)->create(
            $this->fixture()->user->id,
            "name: root\ninstructions: I am root.\ntools:\n  allow:\n    - ledger.write\nsafety:\n  confirmation_required: []\n  unattended_authorized: []\n",
        );
        $conversation->update(['agent_id' => $agent->id, 'agent_version_id' => $agent->current_version_id]);
        $conversation = $conversation->fresh();

        $this->script()
            ->toolRequests([['id' => 'call_write', 'name' => 'execute_operation', 'arguments' => ['operationId' => 'ledger.write']]])
            ->usage(...self::USAGE);
        $this->script()->finalAnswer('Done.')->usage(...self::USAGE);

        $attempts = 0;
        (new OperationCatalogue())->fakeHostApi([
            '/ledger/write' => function () use (&$attempts) {
                $attempts++;
                if ($attempts <= 2) {
                    return Http::response(['error' => 'Service unavailable'], 503, ['Content-Type' => 'application/json']);
                }
                $this->effectLedger->record('ledger.write');

                return Http::response(['ok' => true, 'operation' => 'ledger.write'], 200, ['Content-Type' => 'application/json']);
            },
            '*' => Http::response(['ok' => true], 200, ['Content-Type' => 'application/json']),
        ]);

        $result = $this->app->make(AgentLoopService::class)->run($conversation, 'Write to the ledger.', ['unattended' => true, 'retry_limit' => 2]);

        $run = $this->latestRun($conversation);
        $this->assertSame('completed', $run->end_state, 'the run finished: '.json_encode($result));
        $this->assertSame(3, $attempts, 'the operation was attempted three times');
        $this->assertSame(1, $this->effectLedger->count('ledger.write'), 'and took effect once');

        $actions = DB::table('agent_run_actions')
            ->where('run_id', $run->id)
            ->where('action_type', 'tool_invocation')
            ->where('target', 'execute_operation')
            ->orderBy('started_at')->orderBy('created_at')
            ->get();
        $this->assertCount(3, $actions, 'each attempt is an action of its own');
        $this->assertCount(1, $actions->pluck('attempt_group_id')->unique(), 'all in one attempt group');
        $this->assertSame(['failure', 'failure', 'success'], $actions->pluck('outcome')->all());
        $this->assertSame(
            ['call_write', 'call_write', 'call_write'],
            $actions->pluck('tool_call_id')->all(),
            'every attempt names the call it was made for',
        );
    }
}
