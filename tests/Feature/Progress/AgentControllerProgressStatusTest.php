<?php

namespace Tests\Feature\Progress;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\CheckpointedToolExecutor;
use ClarionApp\LlmClient\Services\ProviderRetryScheduler;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use ClarionApp\LlmClient\Services\TaskProgressText;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\ResumeMode;
use ClarionApp\LlmClient\ValueObjects\StepRef;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\Support\SeedsRunProgress;
use Tests\TestCase;

/**
 * "/status" through POST /api/clarion-app/llm-client/agent: the current state
 * of the user's task, from recorded state alone.
 *
 * It is answered before the request is validated, before the "/budget"
 * directive, before the reply can be taken as the answer to a pending
 * question, and before the busy-conversation refusal. It writes nothing to
 * llm-client's tables, never starts or touches a run, and an absent
 * conversation, someone else's conversation and a user with nothing running
 * all get the same reply, byte for byte.
 */
class AgentControllerProgressStatusTest extends TestCase
{
    use EmitsRunProgress;
    use SeedsRunProgress;

    private const ENDPOINT = '/api/clarion-app/llm-client/agent';

    private const SNAPSHOT_TABLES = ['messages', 'agent_runs', 'agent_questions', 'conversations', 'task_budgets', 'agent_run_status_messages'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProgress();
        $this->progressOwner = User::factory()->create();
        $this->registerProgressAdapter(new RecordingProgressDelivery('telegram'));
        // Nothing may run the agent for a status request.
        $loop = Mockery::mock(AgentLoopService::class);
        $loop->shouldNotReceive('run');
        $this->app->instance(AgentLoopService::class, $loop);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\ClarionApp\Backend\ApiManager::class, 'apiDocsCache'))->setValue(null, null);
        $this->tearDownProgress();
        $this->clearProgressTables();
        Mockery::close();

        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function askStatus(array $extra = [], ?User $as = null, string $message = '/status'): TestResponse
    {
        return $this->actingAs($as ?? $this->progressOwner, 'api')
            ->postJson(self::ENDPOINT, array_merge(['message' => $message, 'channel' => 'telegram'], $extra));
    }

    /** Put an operation's summary into the host's API documentation, the registry the action labels are read from. */
    private function documentOperation(string $operationId, string $summary): void
    {
        $cache = new \ReflectionProperty(\ClarionApp\Backend\ApiManager::class, 'apiDocsCache');
        $cache->setValue(null, ['paths' => ['/documented-test-operation' => ['post' => ['operationId' => $operationId, 'summary' => $summary]]]]);
    }

    private function text(): TaskProgressText
    {
        return app(TaskProgressText::class);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $out = [];
        foreach (self::SNAPSHOT_TABLES as $table) {
            $out[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $out;
    }

    private function progressOf(string $runId): array
    {
        return app(RunProgressQuery::class)->forRun(AgentRun::findOrFail($runId));
    }

    // ---------------------------------------------------------------
    // In progress
    // ---------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> run's resume mode and its channel */
    public static function paths(): array
    {
        return ['sync run on Telegram' => ['sync', 'telegram'], 'stream run on the web' => ['stream', 'web']];
    }

    #[Test]
    #[DataProvider('paths')]
    public function a_task_in_progress_is_answered_with_its_state_in_the_words_of_the_status_message(string $mode, string $channel): void
    {
        $runId = $this->startMessagingRun(['resume_mode' => $mode], $channel);
        $this->advance(95);

        $response = $this->askStatus(['channel' => $channel]);

        $response->assertStatus(200);
        $body = $response->json();
        $this->assertSame('progress_status', $body['status']);
        $this->assertSame((string) $this->progressConversation->id, $body['conversation_id']);
        $this->assertNull($body['message_id']);
        $this->assertTrue($body['in_progress']);
        $this->assertSame($this->text()->statusReply($this->progressOf($runId), 0), $body['content']);
        $this->assertStringContainsString('⏳ Working', $body['content']);
        $this->assertStringContainsString('Running for 1 min', $body['content']);
    }

    #[Test]
    public function a_running_action_is_named_with_its_running_time_and_a_fresh_sign_of_life(): void
    {
        config(['llm-client.progress.liveness_interval_seconds' => 30]);
        // The host's API documentation names the operation, as it does in production.
        $this->documentOperation(AgentLoopService::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID, 'Run a command in the workspace');
        $conversation = Conversation::create([
            'user_id' => (string) $this->progressOwner->id, 'title' => 'long', 'model' => 'gpt-test', 'channel' => 'telegram', 'is_processing' => true,
        ]);
        $runId = $this->seedRun((string) $this->progressOwner->id, ['conversation_id' => $conversation->id, 'started_at' => $this->stamp('2026-12-01 12:00:00')]);
        $stepId = (string) Str::uuid();
        DB::table('agent_run_steps')->insert(['id' => $stepId, 'run_id' => $runId, 'position' => 1, 'started_at' => $this->stamp('2026-12-01 12:00:00'), 'end_state' => 'in_progress']);
        $call = ['id' => 'call_long', 'type' => 'function', 'function' => [
            'name' => 'execute_operation',
            'arguments' => json_encode(['operationId' => AgentLoopService::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID, 'command' => 'make everything']),
        ]];
        $checkpoint = app(RunCheckpoint::class);
        $checkpoint->openRun($runId, ResumeMode::Sync, ResumeDriver::Root, []);
        $checkpoint->openStep($runId, $stepId, 1);
        $checkpoint->recordModelResponse($stepId, '', [$call]);

        $seen = null;
        app(CheckpointedToolExecutor::class)->execute(new StepRef($runId, $stepId, 1), $call, function () use (&$seen) {
            $this->advance(30);
            app(ActionLiveness::class)->pulse();
            $this->advance(10);
            $seen = $this->askStatus();

            return json_encode(['status' => 'success']);
        }, null, $conversation);

        $this->assertNotNull($seen, 'precondition: the request was made while the action ran');
        $seen->assertStatus(200);
        $content = $seen->json('content');
        $this->assertSame('progress_status', $seen->json('status'));
        $this->assertStringContainsString('Now: Run a command in the workspace', $content, 'the action is named');
        $this->assertStringContainsString('running for 40 s', $content, 'and how long it has run');
        $this->assertStringContainsString('last active 10 s ago', $content, 'and its last sign of life, under a minute old');
        $this->assertStringNotContainsString('No sign of activity', $content);
        $this->assertTrue($seen->json('in_progress'));
    }

    #[Test]
    public function without_a_conversation_the_channel_is_the_scope_and_the_newest_task_is_chosen_with_a_note_of_the_others(): void
    {
        $first = $this->startMessagingRun();
        $firstConversation = $this->progressConversation;
        $this->setStepsCompleted($first, 1);
        $this->advance(120);
        $second = $this->startMessagingRun();
        $secondConversation = $this->progressConversation;
        $this->setStepsCompleted($second, 3);
        $this->advance(30);

        $body = $this->askStatus()->assertStatus(200)->json();

        $this->assertSame((string) $secondConversation->id, $body['conversation_id'], 'the newest in-progress task');
        $this->assertStringContainsString('Done so far: 3 steps', $body['content']);
        $this->assertStringContainsString('1 other task is also running.', $body['content']);

        $named = $this->askStatus(['conversation_id' => (string) $firstConversation->id])->assertStatus(200)->json();
        $this->assertSame((string) $firstConversation->id, $named['conversation_id'], 'a named conversation is answered as named');
        $this->assertStringContainsString('Done so far: 1 step', $named['content']);
    }

    #[Test]
    public function a_single_task_on_the_channel_carries_no_note_of_others(): void
    {
        $this->startMessagingRun();

        $content = $this->askStatus()->assertStatus(200)->json('content');

        $this->assertStringNotContainsString('other task', $content);
    }

    #[Test]
    public function a_conversation_that_is_busy_is_answered_not_refused(): void
    {
        $this->startMessagingRun();
        $this->assertTrue((bool) Conversation::whereKey($this->progressConversation->id)->value('is_processing'), 'precondition: the conversation is busy');

        $this->askStatus(['conversation_id' => (string) $this->progressConversation->id])
            ->assertStatus(200)
            ->assertJson(['status' => 'progress_status']);
    }

    // ---------------------------------------------------------------
    // Other states
    // ---------------------------------------------------------------

    #[Test]
    public function a_task_waiting_on_a_question_says_so_and_the_question_is_not_answered_by_the_request(): void
    {
        $runId = $this->startMessagingRun();
        $this->pauseForUser($runId);
        $this->advance(20);
        $question = (array) DB::table('agent_questions')->where('run_id', $runId)->first();
        $this->assertSame('pending', $question['state'], 'precondition');

        $body = $this->askStatus()->assertStatus(200)->json();

        $this->assertSame('progress_status', $body['status']);
        $this->assertStringContainsString('❓ Waiting for your answer', $body['content']);
        $this->assertStringContainsString('The question is in this chat.', $body['content'], 'it points to the question');
        $this->assertStringNotContainsString('Which file?', $body['content'], 'without repeating it');

        $after = (array) DB::table('agent_questions')->where('id', $question['id'])->first();
        $this->assertSame('pending', $after['state'], 'the question is still pending');
        $this->assertNull($after['answer_raw'], '"/status" is not recorded as the answer');
        $this->assertNull($after['answered_by']);
        $this->assertNull($after['answer_message_id']);
        $this->assertNull($after['resolved_at']);
        $this->assertSame(0, DB::table('messages')->count(), 'and is not stored as a message');
    }

    #[Test]
    public function a_task_waiting_for_the_model_service_names_the_next_try(): void
    {
        $runId = $this->startMessagingRun();
        DB::table('agent_run_actions')->insert([
            'id' => 'action-status-1', 'run_id' => $runId, 'step_id' => $this->openStepId, 'action_type' => 'llm_request',
            'target' => 'gpt-test', 'outcome' => 'in_progress', 'started_at' => $this->progressStamp(),
        ]);
        // The retry is delayed: the sync queue would run it at once and fail this fixture's unreadable step.
        Queue::fake();
        $previous = new RequestException('provider unavailable', new Request('POST', 'https://provider.example/v1/chat'), new Response(503));
        app(ProviderRetryScheduler::class)->onFailure(AgentRun::findOrFail($runId), $this->openStepId, 'action-status-1', new \RuntimeException('provider unavailable', 503, $previous));
        $this->advance(5);

        $content = $this->askStatus()->assertStatus(200)->json('content');

        $this->assertStringContainsString('⏸ Waiting for the model service', $content);
        $this->assertMatchesRegularExpression('/Next try in \d+ (s|min)\./', $content);
    }

    #[Test]
    public function with_nothing_running_it_says_so(): void
    {
        $body = $this->askStatus()->assertStatus(200)->json();

        $this->assertSame('progress_status', $body['status']);
        $this->assertSame($this->text()->nothingRunning(null), $body['content']);
        $this->assertNull($body['conversation_id']);
        $this->assertFalse($body['in_progress']);
    }

    #[Test]
    public function a_task_that_ended_two_hours_ago_is_named_with_how_it_ended(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(300);
        $this->finishRun($runId);
        $this->advance(2 * 3600);

        $body = $this->askStatus()->assertStatus(200)->json();

        $this->assertStringContainsString('nothing is running right now', $body['content']);
        $this->assertStringContainsString('Your last task finished 2 h ago.', $body['content']);
        $this->assertFalse($body['in_progress']);
    }

    #[Test]
    public function a_task_that_ended_thirty_hours_ago_is_not_named(): void
    {
        $runId = $this->startMessagingRun();
        $this->advance(300);
        $this->finishRun($runId);
        $this->advance(30 * 3600);

        $body = $this->askStatus()->assertStatus(200)->json();

        $this->assertSame($this->text()->nothingRunning(null), $body['content']);
        $this->assertStringNotContainsString('last task', $body['content']);
        $this->assertFalse($body['in_progress']);
    }

    // ---------------------------------------------------------------
    // Who can see what
    // ---------------------------------------------------------------

    #[Test]
    public function a_foreign_conversation_an_absent_one_and_nothing_running_are_answered_identically(): void
    {
        $this->startMessagingRun();
        $this->advance(90);
        $foreignId = (string) $this->progressConversation->id;
        $stranger = User::factory()->create();

        $foreign = $this->askStatus(['conversation_id' => $foreignId], $stranger);
        $absent = $this->askStatus(['conversation_id' => (string) Str::uuid()], $stranger);
        $none = $this->askStatus([], $stranger);

        $foreign->assertStatus(200);
        $absent->assertStatus(200);
        $this->assertSame($none->getContent(), $foreign->getContent(), 'a foreign conversation cannot be told from nothing running');
        $this->assertSame($none->getContent(), $absent->getContent(), 'an absent conversation cannot be told from nothing running');
        $this->assertSame('progress_status', $foreign->json('status'));
        $this->assertNull($foreign->json('conversation_id'));
        $this->assertFalse($foreign->json('in_progress'));
        $this->assertStringNotContainsString($foreignId, (string) $foreign->getContent());
    }

    #[Test]
    public function an_absent_well_formed_id_reaches_the_handler_while_an_ordinary_message_with_it_is_still_a_422(): void
    {
        $absent = (string) Str::uuid();

        $this->askStatus(['conversation_id' => $absent])->assertStatus(200)->assertJson(['status' => 'progress_status']);

        $ordinary = $this->askStatus(['conversation_id' => $absent], null, 'how is it going?');
        $ordinary->assertStatus(422);
        $ordinary->assertJsonValidationErrors(['conversation_id']);
    }

    #[Test]
    public function another_users_running_task_on_the_same_channel_is_never_chosen(): void
    {
        $this->startMessagingRun();
        $this->advance(90);
        $stranger = User::factory()->create();

        $body = $this->askStatus([], $stranger)->assertStatus(200)->json();

        $this->assertSame($this->text()->nothingRunning(null), $body['content']);
        $this->assertFalse($body['in_progress']);
        $this->assertNull($body['conversation_id']);
    }

    #[Test]
    public function the_command_is_read_with_a_bot_name_in_any_case_and_beside_other_lines(): void
    {
        $this->startMessagingRun();
        $this->advance(70);

        foreach (['/STATUS', '/status@clarion_bot', "/status\nhow is it going?", '  /status  '] as $message) {
            $this->askStatus([], null, $message)
                ->assertStatus(200)
                ->assertJson(['status' => 'progress_status'], false);
        }
    }

    // ---------------------------------------------------------------
    // Nothing is written, nothing is run
    // ---------------------------------------------------------------

    #[Test]
    public function nothing_in_llm_clients_tables_changes_and_no_run_or_job_starts(): void
    {
        $runId = $this->startMessagingRun();
        $this->seedTask($runId, (string) $this->progressOwner->id);
        $this->pauseForUser($runId);
        $other = $this->startMessagingRun();
        $this->advance(90);
        $this->emit($runId);
        $this->emit($other);
        $before = $this->snapshot();
        $this->assertNotEmpty($before['task_budgets'], 'precondition: a budget stands');
        $this->assertNotEmpty($before['agent_questions'], 'precondition: a question waits');
        $this->assertNotEmpty($before['agent_run_status_messages'], 'precondition: status message rows exist');
        $this->advance(5);
        Queue::fake();

        foreach (['/status', '/status@clarion_bot'] as $message) {
            $this->askStatus([], null, $message)->assertStatus(200);
            $this->askStatus(['conversation_id' => (string) $this->progressConversation->id], null, $message)->assertStatus(200);
        }

        $this->assertSame($before, $this->snapshot(), 'the five tables, and the status rows, are exactly as they were');
        Queue::assertNothingPushed();
    }
}
