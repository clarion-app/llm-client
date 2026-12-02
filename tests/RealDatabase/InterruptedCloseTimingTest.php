<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\FaultInjector;
use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\RoleAssignmentService;
use ClarionApp\LlmClient\Services\TaskResumeText;
use ClarionApp\LlmClient\ValueObjects\ModelRole;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\GeneratorConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Harness\DeterministicEmbedder;
use Tests\Integration\Harness\DrivesDatabaseQueue;
use Tests\Integration\Harness\OperationCatalogue;
use Tests\Integration\Harness\ResponseScript;
use Tests\Integration\Harness\ScriptedTransport;
use Tests\Support\InjectedFault;
use Tests\Support\SnapshotFaultInjector;

/**
 * How a task whose worker died is closed, on the engine production runs
 * (strict mode, microsecond timestamps, bounded string columns).
 *
 * The task is a real run whose model call is lost with its worker (a fault
 * at the call, the tables put back as the kill left them). The clock moves in
 * steps; the real sweep commands run onto a database queue and a real
 * `queue:work --once` takes what they queue.
 *
 *  - The lost call ends at the last sign of life of its worker, to the
 *    microsecond, and its duration is the time between its start and that sign.
 *  - A cancelled task whose worker died is closed cancelled by either sweep,
 *    with an end reason that fits its column, and no cancelled run is ever
 *    written abandoned.
 */
#[Group('real-db')]
class InterruptedCloseTimingTest extends RealDatabaseTestCase
{
    use DrivesDatabaseQueue;

    protected array $seedTables = [
        'agent_runs', 'agent_run_steps', 'agent_run_actions', 'agent_run_resume_events',
        'conversations', 'messages', 'task_budgets', 'usage_records', 'agent_questions', 'jobs',
    ];

    private string $userId = '';

    private SnapshotFaultInjector $injector;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function stamp(Carbon $at): string
    {
        return $at->copy()->utc()->format('Y-m-d H:i:s.u');
    }

    /** The user, the model, a scripted provider that answers at once, and a fault injector. */
    private function prepare(): Conversation
    {
        $config = $this->app['config'];
        $config->set('llm-client.run_trace.enabled', true);
        $config->set('llm-client.memory.embedding.dimension', 8);
        $config->set('llm-client.progress.liveness_interval_seconds', 0);

        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }
        $user = User::create([
            'id' => (string) Str::uuid(),
            'name' => 'Timing User',
            'email' => 'timing-'.Str::uuid().'@example.com',
            'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
        ]);
        $this->userId = $user->id;
        $server = Server::create([
            'id' => (string) Str::uuid(),
            'name' => 'Timing Server',
            'provider_type' => 'openai',
            'server_url' => 'https://api.openai.com/v1/chat/completions',
            'token' => 'sk-test-token',
        ]);
        app(RoleAssignmentService::class)->set(ModelRole::Inference, $user->id, $server->id, 'gpt-4o');

        $script = new ResponseScript();
        $script->finalAnswer('Done.')->usage(10, 10);
        $transport = new ScriptedTransport($script, new DeterministicEmbedder(8));
        $this->injector = new SnapshotFaultInjector();
        $this->app->instance(FaultInjector::class, $this->injector);
        $injector = $this->injector;
        // The process dies while the model call is in flight: the provider never answers it.
        $this->app->bind('llm-client.http_handler', function () use ($transport, $injector) {
            $stack = $transport->handlerStack();
            $stack->push(fn (callable $next) => function ($request, $options) use ($next, $injector) {
                if (str_contains((string) $request->getUri(), 'chat/completions')) {
                    $injector->reach('during_model_call');
                }

                return $next($request, $options);
            });

            return $stack;
        });

        $document = ['openapi' => '3.0.0', 'info' => ['title' => 'Ledger API', 'version' => '1.0.0'], 'paths' => []];
        $this->app->instance(Generator::class, new class($document) extends Generator
        {
            public function __construct(private array $document)
            {
            }

            public function __invoke(?GeneratorConfig $config = null)
            {
                return $this->document;
            }
        });
        $catalogue = new OperationCatalogue();
        $catalogue->seed($document);
        $catalogue->fakeHostApi([
            '/chat/completions' => fn () => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => json_encode(['title' => 'Timing'])]]]], 200, ['Content-Type' => 'application/json']),
        ]);

        return Conversation::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'server_id' => $server->id,
            'model' => 'gpt-4o',
            'title' => 'Timing task',
            'character' => 'Assistant',
        ]);
    }

    /**
     * The task starts and its worker dies during its first model call. The clock runs while the task
     * does (a write that changes nothing counts no row on this engine, so a frozen clock is not one
     * a task can run on); it is moved only once the task is dead.
     */
    private function killedDuringModelCall(): Conversation
    {
        $this->assertReady();
        $conversation = $this->prepare();
        $this->app->forgetScopedInstances();

        $this->injector->arm('during_model_call', 1, ['agent_runs', 'agent_run_steps', 'agent_run_actions']);
        $died = false;
        try {
            $this->app->make(AgentLoopService::class)->run($conversation, 'Do the task.');
        } catch (InjectedFault) {
            $died = true;
            $this->injector->restore();
        }
        $this->assertTrue($died, 'precondition: the worker died during its model call');
        $this->assertSame('in_progress', $this->runOf($conversation)->end_state);

        return $conversation;
    }

    private function runOf(Conversation $conversation): object
    {
        $row = DB::table('agent_runs')->where('conversation_id', $conversation->id)->where('kind', 'interactive')->orderByDesc('started_at')->first();
        $this->assertNotNull($row, 'the run exists');

        return $row;
    }

    private function sweepAt(Carbon $at, string $command): void
    {
        Carbon::setTestNow($at);
        $this->runCommandOnDatabaseQueue($command);
        $this->workDatabaseQueueUntilDone(ResumeInterruptedRunJob::class, (string) config('llm-client.resume.queue', 'default'));
    }

    private function cancel(Conversation $conversation): void
    {
        $this->actingAs(User::findOrFail($this->userId), 'api')
            ->postJson('/api/clarion-app/llm-client/conversation/'.$conversation->id.'/end')
            ->assertStatus(200);
        $this->assertNotNull($this->runOf($conversation)->cancelled_at, 'precondition: the run is marked cancelled');
    }

    private function assertClosedAsCancelled(Conversation $conversation, string $by): void
    {
        $run = $this->runOf($conversation);
        $this->assertSame('stopped_early', $run->end_state, "{$by}: closed cancelled on the real engine");
        $reason = app(TaskResumeText::class)->cancelledReason();
        $this->assertSame($reason, $run->end_reason, "{$by}: the end reason names the cancellation");
        $this->assertLessThanOrEqual(256, mb_strlen((string) $run->end_reason), "{$by}: the end reason fits its column");
        $this->assertSame(1, DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'resume_refused_cancelled')->count(), "{$by}: one refusal event");
        $this->assertSame(0, DB::table('agent_run_steps')->where('run_id', $run->id)->where('end_state', 'in_progress')->count(), "{$by}: no step left open");
        $this->assertSame(
            [],
            DB::table('agent_runs')->whereNotNull('cancelled_at')->where('end_state', 'abandoned')->pluck('id')->all(),
            "{$by}: no run that has a cancelled_at is abandoned",
        );
    }

    #[Test]
    public function r4a_the_lost_call_ends_at_the_last_sign_to_the_microsecond(): void
    {
        $conversation = $this->killedDuringModelCall();
        $run = $this->runOf($conversation);
        $call = DB::table('agent_run_actions')->where('run_id', $run->id)->where('action_type', 'llm_request')->first();
        $this->assertNotNull($call, 'precondition: the model call is open');
        $started = Carbon::parse($call->started_at, 'UTC');
        // 20.530865 s of work after the call started: microseconds must survive the engine.
        $lastSign = $started->copy()->addSeconds(20)->addMicroseconds(530865);
        Carbon::setTestNow($lastSign);
        app(ActionLiveness::class)->beat($run->id);
        $this->assertSame($this->stamp($lastSign), Carbon::parse(DB::table('agent_runs')->where('id', $run->id)->value('last_alive_at'), 'UTC')->format('Y-m-d H:i:s.u'), 'precondition: the last sign of life is stored to the microsecond');

        // The resumed task closes the lost call first; whether it then runs on to its end is not what is measured
        // (the clock stands still from here on, which this engine's row counts cannot run a task under).
        $this->sweepAt($started->copy()->addSeconds(600), 'llm-client:resume-interrupted-runs');

        $closed = DB::table('agent_run_actions')->where('run_id', $run->id)->where('action_type', 'llm_request')->where('outcome', 'unfinished')->get();
        $this->assertCount(1, $closed, 'the lost call is closed unfinished');
        $this->assertSame($this->stamp($lastSign), Carbon::parse($closed[0]->ended_at, 'UTC')->format('Y-m-d H:i:s.u'), 'it ends at its worker\'s last sign of life, to the microsecond');
        $this->assertEqualsWithDelta(20531, (int) $closed[0]->duration_ms, 1, 'its duration is the working time, not the ten minutes it was down');
        $this->assertSame($this->stamp($started), Carbon::parse($closed[0]->started_at, 'UTC')->format('Y-m-d H:i:s.u'));
    }

    #[Test]
    public function r5a_the_resume_sweep_closes_a_cancelled_dead_run_as_cancelled(): void
    {
        $conversation = $this->killedDuringModelCall();
        $this->cancel($conversation);

        $this->sweepAt(Carbon::parse($this->runOf($conversation)->lease_expires_at, 'UTC')->addSeconds(1), 'llm-client:resume-interrupted-runs');

        $this->assertClosedAsCancelled($conversation, 'the resume sweep');
    }

    #[Test]
    public function r5b_the_abandonment_sweep_closes_it_as_cancelled_too(): void
    {
        $conversation = $this->killedDuringModelCall();
        $this->cancel($conversation);
        $lapsed = Carbon::parse($this->runOf($conversation)->lease_expires_at, 'UTC');

        $this->sweepAt($lapsed->addMinutes((int) config('llm-client.run_trace.abandonment_minutes', 60) + 1), 'llm-client:resolve-abandoned-runs');

        $this->assertClosedAsCancelled($conversation, 'the abandonment sweep');
    }
}
