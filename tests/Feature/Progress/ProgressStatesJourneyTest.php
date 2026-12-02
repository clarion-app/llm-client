<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Models\AgentQuestion;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\AgentQuestionService;
use ClarionApp\LlmClient\Services\ProviderRetryScheduler;
use ClarionApp\LlmClient\Services\QuestionAnswerIntake;
use ClarionApp\LlmClient\Services\RunCancellation;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunLease;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use ClarionApp\LlmClient\Services\TaskBudgetGate;
use ClarionApp\LlmClient\Services\TaskBudgetPauser;
use ClarionApp\LlmClient\Services\TaskBudgetService;
use ClarionApp\LlmClient\ValueObjects\AskUserRequest;
use ClarionApp\LlmClient\ValueObjects\OpenedQuestion;
use ClarionApp\LlmClient\ValueObjects\OpenQuestionRequest;
use ClarionApp\LlmClient\ValueObjects\StatedCeilings;
use ClarionApp\LlmClient\ValueObjects\ToolEffect;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * Every state a task can be in is unmistakable, and the same everywhere it is
 * named: on the status message the emission job hands the messaging adapter,
 * in the reply to a status request, and in the progress endpoint's body.
 *
 * Each state is produced by the code that puts a task there in production:
 * the lease claim and sweep, the checkpoint's pause, the question service,
 * the task-budget gate and pauser, the provider retry scheduler,
 * cancellation, closing the run. The status message is sent while the task
 * works, as in production, and the state is then produced; what the person
 * sees is what the job sends for it.
 *
 * The first line of the status message is the automated proxy for "can a
 * reader tell whether the task is working": it must differ from the working
 * line for every other state, and from every other state's line.
 */
class ProgressStatesJourneyTest extends TestCase
{
    use EmitsRunProgress;

    private const CALL = 'call_1';

    private const QUESTION = 'Which file should I change?';

    private RecordingProgressDelivery $adapter;

    private ?string $nextDispatch = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProgress();
        config(['llm-client.progress.silence_threshold_seconds' => 180]);
        Queue::fake([\ClarionApp\LlmClient\Jobs\AgentStreamStepJob::class, \ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob::class]);
        $this->adapter = new RecordingProgressDelivery('telegram');
        $this->registerProgressAdapter($this->adapter);
    }

    protected function tearDown(): void
    {
        foreach (['task_budget_events', 'task_budgets', 'usage_records'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
        $this->tearDownProgress();

        parent::tearDown();
    }

    /** The symbol and wording that open each state's first line. */
    private const HEADLINE = [
        'working' => '⏳ Working',
        'silent' => '⏳ Working — no sign of activity since',
        'question' => '❓ Waiting for your answer',
        'question_stopped' => '⏹ Stopped — waiting for your answer',
        'confirmation' => '❓ Waiting for your confirmation',
        'budget_ceiling' => "❓ Waiting for your decision on this task's limits",
        'provider_retry' => '⏸ Waiting for the model service',
        'interrupted' => '⚠ Interrupted — will continue automatically',
        'resuming' => '↻ Resuming from where it left off',
        'finished' => '✔ Finished',
        'failed' => '✖ Stopped because of an error',
        'user_stopped' => '⏹ Stopped by you',
        'budget_stopped' => "⏹ Stopped at this task's limits",
    ];

    /** scenario => [state, waiting_on, end_detail, ended] */
    private const EXPECTED = [
        'working' => ['working', null, null, false],
        'silent' => ['working', null, null, false],
        'question' => ['waiting_on_user', 'question', null, false],
        'question_stopped' => ['waiting_on_user', 'question_stopped', null, false],
        'confirmation' => ['waiting_on_user', 'confirmation', null, false],
        'budget_ceiling' => ['waiting_on_user', 'budget_ceiling', null, false],
        'provider_retry' => ['waiting_provider_retry', null, null, false],
        'interrupted' => ['interrupted', null, null, false],
        'resuming' => ['resuming', null, null, false],
        'finished' => ['finished', null, null, true],
        'failed' => ['failed', null, null, true],
        'user_stopped' => ['cancelled', null, 'user_stopped', true],
        'budget_stopped' => ['cancelled', null, 'budget_stopped', true],
    ];

    /** @return array<string, array{0: string}> */
    public static function states(): array
    {
        $names = array_keys(self::EXPECTED);

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    /** @return array<string, array{0: string}> */
    public static function nonWorkingStates(): array
    {
        $all = self::states();
        unset($all['working']);

        return $all;
    }

    // ---------------------------------------------------------------
    // Producing each state through its real producer
    // ---------------------------------------------------------------

    private function modelCall(): array
    {
        return ['id' => self::CALL, 'type' => 'function', 'function' => ['name' => 'execute_operation', 'arguments' => json_encode(['operationId' => 'ledger.write'])]];
    }

    /** Anything the state needs to exist before the status message is first sent. */
    private function prepare(string $scenario, string $runId): void
    {
        if ($scenario === 'silent') {
            // A started action: the lease covers it, and it has been quiet.
            app(RunCheckpoint::class)->recordModelResponse($this->openStepId, '', [$this->modelCall()]);
            app(RunCheckpoint::class)->markStarted($this->openStepId, self::CALL, ToolEffect::Effectful, 'action-1', 1500);
        }
    }

    /** Take the task to the state through the code that does it in production. */
    private function produce(string $scenario, string $runId): void
    {
        switch ($scenario) {
            case 'working':
                break;
            case 'silent':
                $this->advance(300);
                break;
            case 'question':
                $this->openQuestion($runId);
                break;
            case 'question_stopped':
                $question = $this->openQuestion($runId);
                $this->assertNotNull(app(AgentQuestionService::class)->expireWithPolicy($question), 'precondition: the question was stopped');
                break;
            case 'confirmation':
                app(RunCheckpoint::class)->markPaused($runId, $this->openStepId, null);
                break;
            case 'budget_ceiling':
                $this->reachCeiling($runId, unattendedTask: false);
                break;
            case 'budget_stopped':
                $this->reachCeiling($runId, unattendedTask: true);
                break;
            case 'provider_retry':
                DB::table('agent_run_actions')->insert([
                    'id' => 'action-retry-1', 'run_id' => $runId, 'step_id' => $this->openStepId, 'action_type' => 'llm_request',
                    'target' => 'gpt-test', 'outcome' => 'in_progress', 'started_at' => $this->progressStamp(),
                ]);
                $previous = new RequestException('provider unavailable', new Request('POST', 'https://provider.example/v1/chat'), new Response(503));
                app(ProviderRetryScheduler::class)->onFailure(AgentRun::findOrFail($runId), $this->openStepId, 'action-retry-1', new \RuntimeException('provider unavailable', 503, $previous));
                break;
            case 'interrupted':
            case 'resuming':
                $this->advance(600);
                $this->nextDispatch = app(RunLease::class)->interruptExpired($runId, self::PROGRESS_DISPATCH, 'working');
                $this->assertNotNull($this->nextDispatch, 'precondition: the sweep marked the run interrupted');
                if ($scenario === 'resuming') {
                    $this->assertTrue(app(RunLease::class)->claim($runId, (string) $this->nextDispatch)->won, 'precondition: the resume job claimed the run');
                }
                break;
            case 'finished':
                $this->finishRun($runId);
                break;
            case 'failed':
                $this->failRun($runId);
                break;
            case 'user_stopped':
                app(RunCancellation::class)->cancelForConversation($this->progressConversation, 'conversation_ended');
                break;
        }
    }

    /** A question asked through the code that asks one in production. */
    private function openQuestion(string $runId, int $waitMinutes = 60): AgentQuestion
    {
        $paused = Message::create([
            'conversation_id' => $this->progressConversation->id, 'role' => 'assistant', 'user' => 'Clarion', 'content' => '', 'responseTime' => 0,
            'tool_data' => ['tool_calls' => [[
                'id' => 'call_ask', 'type' => 'function',
                'function' => ['name' => 'ask_user', 'arguments' => json_encode(['question' => self::QUESTION, 'choices' => ['a.php', 'b.php'], 'wait_minutes' => $waitMinutes])],
            ]]],
        ]);

        $opened = app(AgentQuestionService::class)->open(new OpenQuestionRequest(
            conversation: $this->progressConversation->fresh(),
            request: new AskUserRequest(self::QUESTION, ['a.php', 'b.php'], false, requestedWaitMinutes: $waitMinutes),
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

    /**
     * The task reaches its step ceiling: the gate refuses the step, and the
     * pauser pauses the task and asks the person (or, for a task that has
     * nobody to ask, halts it).
     */
    private function reachCeiling(string $runId, bool $unattendedTask): void
    {
        $conversation = $this->progressConversation->fresh();
        $task = app(TaskBudgetService::class)->forNewRun($conversation, new StatedCeilings(maxSteps: 2), $unattendedTask, $runId);
        $this->assertNotNull($task, 'precondition: the task has a budget');
        $gate = app(TaskBudgetGate::class);
        $gate->beforeStep($conversation, $runId);
        $gate->beforeStep($conversation, $runId);
        $decision = $gate->beforeStep($conversation, $runId);
        $this->assertTrue($decision->isStop(), 'precondition: the gate refused the third step');
        app(TaskBudgetPauser::class)->pause($conversation, $task->fresh(), $decision, $runId, $this->openStepId, 3, 'sync');
    }

    /** The task is working with its status message sent, then takes the state; the job runs for it. */
    private function journey(string $scenario): string
    {
        $runId = $this->startMessagingRun();
        $this->prepare($scenario, $runId);
        $this->advance(61);
        $this->emit($runId);
        $this->assertCount(1, $this->adapter->sends(), 'precondition: the status message was sent while the task worked');
        $this->assertStringContainsString(self::HEADLINE['working'], $this->firstLine($this->adapter->sends()[0]['text']), 'precondition: it said working');

        $this->produce($scenario, $runId);
        if ($scenario !== 'silent') {
            $this->advance(1);
        }
        $this->emit($runId);

        return $runId;
    }

    /** @return array<string, mixed> */
    private function endpoint(string $runId): array
    {
        return $this->actingAs($this->progressOwner, 'api')
            ->getJson("/api/clarion-app/llm-client/agent-runs/{$runId}/progress")
            ->assertStatus(200)
            ->json();
    }

    /** @return array<string, mixed> */
    private function statusReply(): array
    {
        return $this->actingAs($this->progressOwner, 'api')
            ->postJson('/api/clarion-app/llm-client/agent', ['message' => '/status', 'channel' => 'telegram', 'conversation_id' => (string) $this->progressConversation->id])
            ->assertStatus(200)
            ->json();
    }

    // ---------------------------------------------------------------
    // AC5.5, SC-008: the same state on all three surfaces
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('states')]
    public function the_status_message_the_status_reply_and_the_endpoint_name_the_same_state(string $scenario): void
    {
        [$state, $waitingOn, $endDetail, $ended] = self::EXPECTED[$scenario];
        $runId = $this->journey($scenario);

        // The endpoint.
        $body = $this->endpoint($runId);
        $this->assertSame($state, $body['state'], 'the endpoint names the state the producer left the task in');
        $this->assertSame($waitingOn, $body['waiting_on'] ?? null, 'and what a waiting task waits on');
        $this->assertSame($endDetail, $body['end_detail'] ?? null, 'and how a stopped task was stopped');

        // The status message.
        $last = $this->adapter->lastCall();
        $this->assertNotSame('deliver', $last['kind'], 'the last thing sent was progress, not a plain delivery');
        if ($scenario === 'working') {
            $this->assertSame('send', $last['kind'], 'a working task has only its first message');
        } else {
            $this->assertSame('edit', $last['kind'], 'the state is shown by editing the one status message');
            $this->assertSame('ref-1', $last['ref']);
        }
        $this->assertSame($state, $last['presentation']->state, 'the presentation names the endpoint\'s state');
        $line = $this->firstLine($last['text']);
        $this->assertStringStartsWith('Task status', $line);
        $this->assertStringContainsString(self::HEADLINE[$scenario], $line, "the status message's first line names {$scenario}");
        $this->assertSame($ended, $last['presentation']->final, 'only an ended task gets the closing edit');

        // The reply to "/status".
        $reply = $this->statusReply();
        $this->assertSame('progress_status', $reply['status']);
        $replyLine = $this->firstLine($reply['content']);
        $this->assertStringStartsWith('Task status', $replyLine);
        if ($ended) {
            if ($scenario !== 'user_stopped') {
                // A task the user stopped may still be closing, and is then still in progress.
                $this->assertFalse($reply['in_progress'], 'nothing is running any more');
            }
            $how = ['finished' => 'finished', 'failed' => 'error', 'user_stopped' => 'stopped', 'budget_stopped' => 'stopped'][$scenario];
            $this->assertStringContainsStringIgnoringCase($how, $reply['content'], 'the reply says how the task ended');
        } else {
            $this->assertTrue($reply['in_progress']);
            $this->assertStringContainsString(self::HEADLINE[$scenario], $replyLine, "the reply names {$scenario}, as the status message does");
        }
    }

    #[Test]
    #[DataProvider('nonWorkingStates')]
    public function every_other_state_reads_differently_from_working_on_its_first_line(string $scenario): void
    {
        $this->journey($scenario);

        $line = $this->firstLine($this->adapter->lastCall()['text']);
        $this->assertStringStartsNotWith('Task status — Working', $line, 'not the same words as "Working"');
        if ($scenario !== 'silent') {
            $this->assertStringNotContainsString(self::HEADLINE['working'], $line, "{$scenario} is not mistaken for a task that is working");
        } else {
            $this->assertStringContainsString('no sign of activity since', $line, 'a silent task says so on its first line');
        }

        foreach (self::HEADLINE as $other => $headline) {
            if ($other !== $scenario && $other !== 'working' && !($other === 'silent' || $scenario === 'silent')) {
                $this->assertStringNotContainsString($headline, $line, "{$scenario} is not mistaken for {$other}");
            }
        }
    }

    #[Test]
    public function the_first_lines_of_all_the_states_are_all_different(): void
    {
        $lines = [];
        foreach (array_keys(self::EXPECTED) as $scenario) {
            $this->tearDownProgress();
            $this->setUpProgress();
            $this->adapter = new RecordingProgressDelivery('telegram');
            $this->registerProgressAdapter($this->adapter);
            $this->progressOwner = null;
            $this->journey($scenario);
            $lines[$scenario] = $this->firstLine($this->adapter->lastCall()['text']);
        }

        $this->assertCount(count(self::EXPECTED), array_unique($lines), 'no two states share a first line: '.json_encode($lines, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_waiting_task_says_where_to_look_and_a_task_waiting_to_retry_says_when(): void
    {
        $this->journey('provider_retry');
        $this->assertMatchesRegularExpression('/Next try in \d+ (s|min)/', $this->adapter->lastCall()['text'], 'it says when the model service will next be tried');

        $this->tearDownProgress();
        $this->setUpProgress();
        $this->adapter = new RecordingProgressDelivery('telegram');
        $this->registerProgressAdapter($this->adapter);
        $this->progressOwner = null;
        $this->journey('question_stopped');
        $this->assertStringContainsString('Answer the question in this chat to continue.', $this->adapter->lastCall()['text'], 'it says that answering continues the task');
    }

    // ---------------------------------------------------------------
    // AC5.1: a question changes the status message and arrives as its own message
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('askingStates')]
    public function a_task_that_asks_changes_its_status_message_and_the_question_is_its_own_message(string $scenario): void
    {
        $runId = $this->journey($scenario);

        $progressCalls = $this->adapter->progressCalls();
        $this->assertSame('send', $progressCalls[0]['kind']);
        $this->assertSame('edit', $progressCalls[1]['kind'], 'the status message changed promptly');
        $this->assertSame('waiting_on_user', $progressCalls[1]['presentation']->state);

        $asked = $this->adapter->delivers();
        $this->assertNotEmpty($asked, 'the question or request was delivered as a message of its own');
        $statusPosition = array_search($progressCalls[0], $this->adapter->calls, true);
        $askedPosition = array_search($asked[0], $this->adapter->calls, true);
        $this->assertGreaterThan($statusPosition, $askedPosition, 'it comes after the status message in the conversation, so it is not hidden by it');
        foreach ($progressCalls as $call) {
            $this->assertStringNotContainsString(self::QUESTION, $call['text'], 'the status message does not carry the question');
        }
        $this->assertSame(1, (int) $this->statusRow($runId)->messages_sent, 'and no second status message was sent');
    }

    /** @return array<string, array{0: string}> */
    public static function askingStates(): array
    {
        return ['a question' => ['question'], 'a ceiling prompt' => ['budget_ceiling']];
    }

    // ---------------------------------------------------------------
    // AC5.4: nothing more after a task has ended
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('endedStates')]
    public function after_a_task_has_ended_no_further_update_is_sent(string $scenario): void
    {
        $runId = $this->journey($scenario);
        $this->assertNotNull($this->statusRow($runId)->finalized_at, 'the closing edit finalized the row');
        $calls = count($this->adapter->calls);

        for ($i = 0; $i < 20; $i++) {
            $this->advance(120);
            $this->emit($runId);
        }
        $this->assertNotContains($runId, $this->sweptRuns(), 'the sweep does not ask for it again');
        $this->assertSame($calls, count($this->adapter->calls), 'no further call to the adapter after the closing edit');
    }

    /** @return array<string, array{0: string}> */
    public static function endedStates(): array
    {
        return [
            'stopped by the user' => ['user_stopped'],
            'stopped at its limits' => ['budget_stopped'],
            'failed' => ['failed'],
            'finished' => ['finished'],
        ];
    }

    /** @return list<string> the runs the sweep asks the emission job to look at */
    private function sweptRuns(): array
    {
        Queue::fake([\ClarionApp\LlmClient\Jobs\EmitRunProgressJob::class]);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('llm-client:emit-run-progress'), 'the sweep ran');

        return Queue::pushed(\ClarionApp\LlmClient\Jobs\EmitRunProgressJob::class)->map(fn ($job) => $job->runId)->values()->all();
    }

    // ---------------------------------------------------------------
    // Amended AC5.4: a task stopped on an unanswered question
    // ---------------------------------------------------------------

    #[Test]
    public function a_task_stopped_on_an_unanswered_question_gets_one_edit_then_nothing_for_half_an_hour(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(61);
        $this->emit($runId);
        $this->assertCount(1, $this->adapter->progressCalls(), 'precondition: the status message was sent');

        $question = $this->openQuestion($runId);
        $this->advance(5);
        $this->emit($runId);
        $this->assertSame('waiting_on_user', $this->adapter->lastCall()['presentation']->state);
        $callsAsking = count($this->adapter->progressCalls());

        $this->assertNotNull(app(AgentQuestionService::class)->expireWithPolicy($question), 'precondition: the question went unanswered and work stopped');
        $this->advance(5);
        $this->emit($runId);

        $progress = $this->adapter->progressCalls();
        $this->assertCount($callsAsking + 1, $progress, 'one edit for the stop');
        $stop = $progress[array_key_last($progress)];
        $this->assertSame('edit', $stop['kind']);
        $this->assertStringContainsString('Stopped — waiting for your answer', $this->firstLine($stop['text']), 'it says the task stopped');
        $this->assertStringContainsString('Answer the question in this chat to continue.', $stop['text'], 'and that answering continues it');
        $this->assertNull($this->statusRow($runId)->finalized_at, 'the task is not over: an answer continues it');

        $calls = count($this->adapter->calls);
        for ($minute = 1; $minute <= 30; $minute++) {
            $this->advance(60);
            $this->emit($runId);
        }
        $this->assertSame($calls, count($this->adapter->calls), 'nothing is sent over thirty idle minutes');
    }

    #[Test]
    public function a_late_answer_that_resumes_the_stopped_task_is_a_change_of_state(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(61);
        $this->emit($runId);
        $question = $this->openQuestion($runId);
        $this->assertNotNull(app(AgentQuestionService::class)->expireWithPolicy($question));
        $this->advance(5);
        $this->emit($runId);
        $this->assertSame('question_stopped', $this->endpoint($runId)['waiting_on'], 'precondition: stopped on the question');
        $callsBefore = count($this->adapter->progressCalls());

        // The late answer, taken by the answer intake as a typed reply to the stopped question.
        $intake = app(QuestionAnswerIntake::class)->accept($this->progressConversation->fresh(), (string) $this->progressOwner->id, 'a.php');
        $this->assertSame(\ClarionApp\LlmClient\ValueObjects\IntakeResult::ANSWERED, $intake->kind, 'precondition: the stopped question took the answer');
        // The resumer then takes the run under a fresh claim, as QuestionResumer::resume() does before it continues the work.
        $dispatch = app(RunLease::class)->mintDispatch($runId, ['paused']);
        $this->assertNotNull($dispatch, 'precondition: the run was paused on the question');
        $this->assertTrue(app(RunLease::class)->claim($runId, $dispatch)->won, 'precondition: the resumer claimed the run');
        $this->advance(5);
        $this->emit($runId);

        $progress = $this->adapter->progressCalls();
        $this->assertCount($callsBefore + 1, $progress, 'the continuation is shown');
        $this->assertSame('edit', $progress[array_key_last($progress)]['kind']);
        $this->assertSame('working', $progress[array_key_last($progress)]['presentation']->state);
        $this->assertStringContainsString(self::HEADLINE['working'], $this->firstLine($progress[array_key_last($progress)]['text']));
        $this->assertSame('working', app(RunProgressQuery::class)->forRun(AgentRun::findOrFail($runId))['state']);
    }
}
