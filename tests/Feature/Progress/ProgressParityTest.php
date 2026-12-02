<?php

namespace Tests\Feature\Progress;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Jobs\AgentStreamStepJob;
use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\ProviderRetryScheduler;
use ClarionApp\LlmClient\Services\RunCancellation;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunLease;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use ClarionApp\LlmClient\Services\RunTraceRecorder;
use ClarionApp\LlmClient\Services\TaskProgressText;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SeedsRunProgress;
use Tests\TestCase;

/**
 * One state, named the same everywhere. For each state a task can be in,
 * reached through the code that really puts a task there (the lease claim and
 * sweep, the provider retry scheduler, the checkpoint's pause, cancellation,
 * closing the run), the state in the progress endpoint's body must be the
 * state whose headline begins the progress text rendered from the same view.
 *
 * Legs still to be added in later phases:
 *  - the presentation the emitter hands an adapter (added with the emitter's tests);
 *  - the reply to a status request (added with the status-request tests).
 */
class ProgressParityTest extends TestCase
{
    use SeedsRunProgress;

    private const RUN = '8d1f0a52-6a1e-4a54-a4a4-0c3c1f6e2a10';

    private const DISPATCH = '10000000-0000-0000-0000-000000000001';

    private const STEP = '8d1f0a52-6a1e-4a54-a4a4-0c3c1f6e2a11';

    /** The symbol that opens each state's headline on line 1. */
    private const SYMBOL = [
        'working' => '⏳',
        'waiting_on_user' => '❓',
        'waiting_provider_retry' => '⏸',
        'interrupted' => '⚠',
        'resuming' => '↻',
        'finished' => '✔',
        'failed' => '✖',
        'cancelled' => '⏹',
    ];

    private User $owner;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        config(['llm-client.run_trace.enabled' => true, 'llm-client.resume.enabled' => true]);
        Queue::fake([AgentStreamStepJob::class, ResumeInterruptedRunJob::class]);
        $this->owner = User::factory()->create();
    }

    protected function tearDown(): void
    {
        $this->clearProgressTables();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** A run in its second step, claimed by this process as a worker holds it. */
    private function claimedRun(): string
    {
        $this->conversation = Conversation::create([
            'user_id' => (string) $this->owner->id,
            'title' => 'parity',
            'model' => 'gpt-test',
            'channel' => 'web',
            'is_processing' => true,
        ]);
        DB::table('agent_runs')->insert([
            'id' => self::RUN,
            'kind' => 'interactive',
            'user_id' => (string) $this->owner->id,
            'conversation_id' => $this->conversation->id,
            'started_at' => $this->stamp('2026-12-01 11:50:00'),
            'end_state' => 'in_progress',
            'checkpoint_version' => 1,
            'resume_mode' => 'sync',
            'resume_driver' => 'root',
            'resume_state' => 'working',
            'dispatch_id' => self::DISPATCH,
            'consecutive_interruptions' => 0,
            'provider_attempts' => 0,
        ]);
        DB::table('agent_run_steps')->insert(['id' => 'step-parity-1', 'run_id' => self::RUN, 'position' => 1, 'started_at' => $this->stamp('2026-12-01 11:50:00'),
            'ended_at' => $this->stamp('2026-12-01 11:51:00'), 'end_state' => 'completed', 'iteration' => 1, 'checkpoint_state' => 'committed']);
        DB::table('agent_run_steps')->insert(['id' => self::STEP, 'run_id' => self::RUN, 'position' => 2, 'started_at' => $this->stamp('2026-12-01 11:59:00'),
            'end_state' => 'in_progress', 'iteration' => 2, 'checkpoint_state' => 'open',
            'checkpoint' => json_encode(['v' => 1, 'iteration' => 2, 'model' => null, 'calls' => []])]);
        $this->assertTrue(app(RunLease::class)->claim(self::RUN, self::DISPATCH)->won, 'precondition: the worker holds the run');

        return self::RUN;
    }

    /** Take the run to the named state through the code that does it in production. */
    private function reach(string $scenario): string
    {
        $runId = $this->claimedRun();

        switch ($scenario) {
            case 'working':
                break;
            case 'waiting_on_user':
                app(RunCheckpoint::class)->markPaused($runId, self::STEP, null);
                break;
            case 'waiting_provider_retry':
                DB::table('agent_run_actions')->insert([
                    'id' => 'action-parity-1', 'run_id' => $runId, 'step_id' => self::STEP, 'action_type' => 'llm_request',
                    'target' => 'gpt-test', 'outcome' => 'in_progress', 'started_at' => $this->stamp('2026-12-01 12:00:00'),
                ]);
                $previous = new RequestException('provider unavailable', new Request('POST', 'https://provider.example/v1/chat'), new Response(503));
                app(ProviderRetryScheduler::class)->onFailure(AgentRun::findOrFail($runId), self::STEP, 'action-parity-1', new \RuntimeException('provider unavailable', 503, $previous));
                break;
            case 'interrupted':
            case 'resuming':
                Carbon::setTestNow(Carbon::parse('2026-12-01 12:10:00', 'UTC'));
                $newDispatch = app(RunLease::class)->interruptExpired($runId, self::DISPATCH, 'working');
                $this->assertNotNull($newDispatch, 'precondition: the sweep marked the run interrupted');
                if ($scenario === 'resuming') {
                    $this->assertTrue(app(RunLease::class)->claim($runId, $newDispatch)->won, 'precondition: the resume job claimed the run');
                }
                break;
            case 'cancelled':
                app(RunCancellation::class)->cancelForConversation($this->conversation, 'conversation_ended');
                break;
            case 'finished':
                app(RunTraceRecorder::class)->closeRun($runId, RunEndState::Completed);
                break;
            case 'failed':
                app(RunTraceRecorder::class)->closeRun($runId, RunEndState::Failed, 'the model service refused the request');
                break;
        }

        return $runId;
    }

    /** @return array<string, array{0: string}> */
    public static function states(): array
    {
        $names = ['working', 'waiting_on_user', 'waiting_provider_retry', 'interrupted', 'resuming', 'cancelled', 'finished', 'failed'];

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    #[Test]
    #[DataProvider('states')]
    public function the_endpoint_and_the_progress_text_name_the_same_state(string $scenario): void
    {
        $runId = $this->reach($scenario);

        $body = $this->actingAs($this->owner, 'api')
            ->getJson("/api/clarion-app/llm-client/agent-runs/{$runId}/progress")
            ->assertStatus(200)
            ->json();
        $this->assertSame($scenario, $body['state'], 'the state the producer left the run in');

        $progress = app(RunProgressQuery::class)->forRun(AgentRun::findOrFail($runId));
        $this->assertSame($body['state'], $progress['state'], 'the endpoint serves the progress view unchanged');

        $line = explode("\n", app(TaskProgressText::class)->summary($progress))[0];
        $this->assertStringStartsWith('Task status', $line);
        $this->assertStringContainsString(self::SYMBOL[$scenario], $line, "the headline names {$scenario}");
        foreach (self::SYMBOL as $state => $symbol) {
            if ($state !== $scenario && $symbol !== self::SYMBOL[$scenario]) {
                $this->assertStringNotContainsString($symbol, $line, "the headline does not name {$state}");
            }
        }

        // TODO (emitter tests): the presentation the emitter builds for this run names the same state.
        // TODO (status-request tests): the reply to a status request for this run names the same state.
    }
}
