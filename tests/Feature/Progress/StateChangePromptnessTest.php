<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\AgentQuestion;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\AgentQuestionService;
use ClarionApp\LlmClient\Services\ProviderRetryScheduler;
use ClarionApp\LlmClient\Services\RunCancellation;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunLease;
use ClarionApp\LlmClient\ValueObjects\AskUserRequest;
use ClarionApp\LlmClient\ValueObjects\OpenedQuestion;
use ClarionApp\LlmClient\ValueObjects\OpenQuestionRequest;
use ClarionApp\LlmClient\ValueObjects\ToolEffect;
use ClarionApp\LlmClient\Models\AgentRun;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * A change of state reaches the person promptly because the code that makes
 * the change asks for it, not because a sweep comes round. For each
 * transition, made by the code that makes it in production, the emission job
 * for that run is pushed from the producing call itself. A run that gets no
 * status message has nothing pushed for it.
 *
 * The queue is faked after the scene is set, so only what the transition
 * itself pushes is seen.
 */
class StateChangePromptnessTest extends TestCase
{
    use EmitsRunProgress;

    private const CALL = 'call_1';

    private ?string $nextDispatch = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProgress();
        $this->registerProgressAdapter(new RecordingProgressDelivery('telegram'));
    }

    protected function tearDown(): void
    {
        $this->tearDownProgress();

        parent::tearDown();
    }

    private function modelCall(): array
    {
        return ['id' => self::CALL, 'type' => 'function', 'function' => ['name' => 'execute_operation', 'arguments' => json_encode(['operationId' => 'ledger.write'])]];
    }

    /** Bring the run to the point just before the transition `$scenario` makes. */
    private function prepare(string $scenario, string $runId): void
    {
        $checkpoint = app(RunCheckpoint::class);
        switch ($scenario) {
            case 'call started':
            case 'call completed':
            case 'step committed':
                $checkpoint->recordModelResponse($this->openStepId, '', [$this->modelCall()]);
                if ($scenario !== 'call started') {
                    $checkpoint->markStarted($this->openStepId, self::CALL, ToolEffect::Effectful, 'action-1', 300);
                }
                if ($scenario === 'step committed') {
                    $checkpoint->markCompleted($this->openStepId, self::CALL, ['ok' => true]);
                }
                break;
            case 'claim after a pause':
                $checkpoint->markPaused($runId, $this->openStepId, null);
                break;
            case 'interrupted':
                $this->advance(600);
                break;
            case 'resuming':
                // The detection sweep has already marked it interrupted; the resumer's claim is the transition.
                $this->advance(600);
                $this->nextDispatch = app(RunLease::class)->interruptExpired($runId, self::PROGRESS_DISPATCH, 'working');
                $this->assertNotNull($this->nextDispatch, 'precondition: the run was marked interrupted');
                break;
            case 'provider retry scheduled':
                DB::table('agent_run_actions')->insert([
                    'id' => 'action-retry-1', 'run_id' => $runId, 'step_id' => $this->openStepId, 'action_type' => 'llm_request',
                    'target' => 'gpt-test', 'outcome' => 'in_progress', 'started_at' => $this->progressStamp(),
                ]);
                break;
        }
    }

    /** Make the transition `$scenario` through the code that makes it. */
    private function produce(string $scenario, string $runId): void
    {
        $checkpoint = app(RunCheckpoint::class);
        switch ($scenario) {
            case 'step opened':
                $stepId = (string) Str::uuid();
                DB::table('agent_run_steps')->insert(['id' => $stepId, 'run_id' => $runId, 'position' => 99, 'started_at' => $this->progressStamp(), 'end_state' => 'in_progress']);
                $checkpoint->openStep($runId, $stepId, 3);
                break;
            case 'model response recorded':
                $checkpoint->recordModelResponse($this->openStepId, '', [$this->modelCall()]);
                break;
            case 'call started':
                $checkpoint->markStarted($this->openStepId, self::CALL, ToolEffect::Effectful, 'action-1', 300);
                break;
            case 'call completed':
                $checkpoint->markCompleted($this->openStepId, self::CALL, ['ok' => true]);
                break;
            case 'step committed':
                $checkpoint->commitStep($runId, $this->openStepId, (string) Str::uuid());
                break;
            case 'paused':
                $checkpoint->markPaused($runId, $this->openStepId, null);
                break;
            case 'claim after a pause':
                $this->assertTrue(app(RunLease::class)->claim($runId, self::PROGRESS_DISPATCH)->won);
                break;
            case 'interrupted':
                $this->assertNotNull(app(RunLease::class)->interruptExpired($runId, self::PROGRESS_DISPATCH, 'working'));
                break;
            case 'resuming':
                $this->assertTrue(app(RunLease::class)->claim($runId, (string) $this->nextDispatch)->won);
                break;
            case 'provider retry scheduled':
                $previous = new RequestException('provider unavailable', new Request('POST', 'https://provider.example/v1/chat'), new Response(503));
                app(ProviderRetryScheduler::class)->onFailure(AgentRun::findOrFail($runId), $this->openStepId, 'action-retry-1', new \RuntimeException('provider unavailable', 503, $previous));
                break;
            case 'question opened':
                $this->openQuestion($runId);
                break;
            case 'question stopped':
                // handled by the dedicated test (it needs the question first)
                break;
            case 'finished':
                $this->finishRun($runId);
                break;
            case 'failed':
                $this->failRun($runId);
                break;
        }
    }

    /** @return array<string, array{0: string}> */
    public static function transitions(): array
    {
        $names = [
            'step opened', 'model response recorded', 'call started', 'call completed', 'step committed', 'paused',
            'claim after a pause', 'interrupted', 'resuming', 'provider retry scheduled', 'question opened', 'finished', 'failed',
        ];

        return array_combine($names, array_map(fn ($name) => [$name], $names));
    }

    #[Test]
    #[DataProvider('transitions')]
    public function a_transition_pushes_the_emission_job_for_its_run_from_the_producing_call(string $scenario): void
    {
        $runId = $this->startMessagingRun();
        $this->prepare($scenario, $runId);
        Queue::fake([EmitRunProgressJob::class]);

        $this->produce($scenario, $runId);

        Queue::assertPushed(EmitRunProgressJob::class, fn (EmitRunProgressJob $job) => $job->runId === $runId);
    }

    #[Test]
    public function a_question_being_stopped_pushes_the_emission_job(): void
    {
        $runId = $this->startMessagingRun();
        $question = $this->openQuestion($runId);
        Queue::fake([EmitRunProgressJob::class]);

        $this->assertNotNull(app(AgentQuestionService::class)->expireWithPolicy($question), 'precondition: the question was stopped');

        Queue::assertPushed(EmitRunProgressJob::class, fn (EmitRunProgressJob $job) => $job->runId === $runId);
    }

    #[Test]
    public function the_user_stopping_the_task_pushes_the_emission_job(): void
    {
        $runId = $this->startMessagingRun();
        Queue::fake([EmitRunProgressJob::class]);

        app(RunCancellation::class)->cancelForConversation($this->progressConversation, 'conversation_ended');

        Queue::assertPushed(EmitRunProgressJob::class, fn (EmitRunProgressJob $job) => $job->runId === $runId);
    }

    /**
     * The abandonment sweep ends a task with its own UPDATE, not through
     * closeRun(), so it must ask for the closing update itself: the status
     * message must not read "working" until the next progress sweep.
     */
    #[Test]
    public function a_task_the_abandonment_sweep_ends_pushes_the_emission_job(): void
    {
        $adapter = new RecordingProgressDelivery('telegram');
        $this->registerProgressAdapter($adapter);
        $runId = $this->startMessagingRun();
        $this->advance(61);
        $this->emit($runId);
        $this->assertNotNull($this->statusRow($runId)?->message_ref, 'precondition: the status message was sent');

        $this->advance(2 * 3600);
        Queue::fake([EmitRunProgressJob::class]);

        $this->artisan('llm-client:resolve-abandoned-runs')->assertSuccessful();

        $this->assertSame('abandoned', DB::table('agent_runs')->where('id', $runId)->value('end_state'), 'precondition: the sweep ended the task');
        Queue::assertPushed(EmitRunProgressJob::class, fn (EmitRunProgressJob $job) => $job->runId === $runId);
    }

    #[Test]
    public function the_job_is_pushed_after_commit_on_the_progress_queue(): void
    {
        config(['llm-client.progress.queue' => 'progress']);
        $runId = $this->startMessagingRun();
        Queue::fake([EmitRunProgressJob::class]);

        app(RunCheckpoint::class)->markPaused($runId, $this->openStepId, null);

        Queue::assertPushedOn('progress', EmitRunProgressJob::class);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: bool}> */
    public static function runsWithNoStatusMessage(): array
    {
        return [
            'a web conversation' => ['web', [], true],
            'an unattended run' => ['telegram', ['resume_options' => '{"unattended":true}'], true],
            'progress switched off' => ['telegram', [], false],
        ];
    }

    #[Test]
    #[DataProvider('runsWithNoStatusMessage')]
    public function a_run_that_gets_no_status_message_has_nothing_pushed(string $channel, array $run, bool $enabled): void
    {
        config(['llm-client.progress.enabled' => $enabled]);
        $runId = $this->startMessagingRun($run, $channel);
        Queue::fake([EmitRunProgressJob::class]);

        app(RunCheckpoint::class)->markPaused($runId, $this->openStepId, null);
        $this->finishRun($runId);

        Queue::assertNotPushed(EmitRunProgressJob::class);
    }

    /** Open a question on the run through the code that opens one in production. */
    private function openQuestion(string $runId): AgentQuestion
    {
        $paused = Message::create([
            'conversation_id' => $this->progressConversation->id, 'role' => 'assistant', 'user' => 'Clarion', 'content' => '', 'responseTime' => 0,
            'tool_data' => ['tool_calls' => [[
                'id' => 'call_ask', 'type' => 'function',
                'function' => ['name' => 'ask_user', 'arguments' => json_encode(['question' => 'Which file?', 'choices' => ['a.php', 'b.php'], 'wait_minutes' => 60])],
            ]]],
        ]);

        $opened = app(AgentQuestionService::class)->open(new OpenQuestionRequest(
            conversation: $this->progressConversation->fresh(),
            request: new AskUserRequest('Which file?', ['a.php', 'b.php'], false, requestedWaitMinutes: 60),
            runId: $runId,
            stepId: $this->openStepId,
            actionId: null,
            pausedMessage: $paused,
            toolCallId: 'call_ask',
            resumeMode: OpenQuestionRequest::RESUME_SYNC,
            preamble: null,
            pendingToolResults: [],
            iteration: 2,
        ));
        $this->assertInstanceOf(OpenedQuestion::class, $opened, 'precondition: the question opened');

        return AgentQuestion::findOrFail($opened->question->id);
    }
}
