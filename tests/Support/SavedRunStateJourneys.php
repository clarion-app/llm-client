<?php

namespace Tests\Support;

use ClarionApp\LlmClient\Events\FinishOpenAIConversationResponseEvent;
use ClarionApp\LlmClient\Events\NewConversationMessageEvent;
use ClarionApp\LlmClient\Events\ToolExecutionEvent;
use ClarionApp\LlmClient\Events\UpdateOpenAIConversationResponseEvent;
use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\ConversationChannelRegistry;
use ClarionApp\LlmClient\Services\RunResumer;
use ClarionApp\LlmClient\ValueObjects\ResumeCaller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\Progress\RecordingProgressDelivery;

/**
 * Brings four tasks into the states a node holds between runs, each through
 * the code that really reaches it (the agent loop with a scripted model, a
 * worker killed at a wired point with the tables put back as the kill left
 * them, the resume sweep, the end-conversation endpoint, the progress job):
 *
 * 1. paused, waiting on a pending web question (streamed turn asking it);
 * 2. interrupted: killed, resumed by the sweep, killed again, its lease
 *    lapsed; a checkpointed open step and its resume events;
 * 3. stopped: killed, resumed, killed again, cancelled by its user, then
 *    closed stopped_early by the sweep, with its resume events;
 * 4. in progress in a Telegram conversation, its status message emitted
 *    once and due again.
 *
 * The clock is frozen at $start and moved on; the capture instant returned
 * is the clock when the four states are complete.
 *
 * For an AssembledSystemTestCase using InterruptedRunJourneys.
 */
trait SavedRunStateJourneys
{
    /**
     * @return array{capture_instant: string, user_id: string, runs: array<string, string>, conversations: array<string, string>, question_id: string}
     */
    private function buildSavedRunState(string $start): array
    {
        $this->scenario = 'upgrade_saved_run_state';
        $this->expectInterruptedRun = true;
        Carbon::setTestNow(Carbon::parse($start, 'UTC'));
        config(['llm-client.run_trace.enabled' => true, 'llm-client.resume.enabled' => true, 'llm-client.progress.enabled' => true]);
        Event::fake([
            NewConversationMessageEvent::class,
            UpdateOpenAIConversationResponseEvent::class,
            FinishOpenAIConversationResponseEvent::class,
            ToolExecutionEvent::class,
        ]);

        // PHP 8.6 reports the array session handler's missing create_sid()
        // as the class is first loaded, which turns the first request of a
        // process into a 500; load it once with that report silenced.
        set_error_handler(fn () => true, E_DEPRECATED);
        try {
            class_exists(\Illuminate\Session\ArraySessionHandler::class);
        } finally {
            restore_error_handler();
        }

        $this->setupLedgerJourney();
        $this->app->make(ConversationChannelRegistry::class)->register(new RecordingProgressDelivery('telegram'));
        $fixture = $this->fixture()->build();

        // 1. A web task that asks its user a question on its first streamed turn.
        $this->entryPath = 'stream';
        $questionConversation = $fixture->conversation;
        $this->actingAs($fixture->user, 'api')->postJson('/api/clarion-app/llm-client/message', [
            'conversation_id' => $questionConversation->id,
            'content' => 'Help me tidy up the project.',
        ])->assertStatus(201);
        $this->playStreamedTurn(0, [[
            'id' => 'call_ask',
            'name' => 'ask_user',
            'arguments' => json_encode(['question' => 'Which part should I change first?', 'choices' => ['Backend', 'Frontend', 'Docs']]),
        ]]);
        $this->assertSame(1, $this->stream()->extractDispatchedJobs()->turnCount(), 'the asking task waits: no further model request');
        $pausedRun = $this->latestRun($questionConversation);
        $this->assertSame('pending', DB::table('agent_questions')->where('run_id', $pausedRun->id)->value('state'));
        $this->assertSame('paused', $pausedRun->resume_state);
        $this->entryPath = 'sync';

        // 3. Killed at its second step, resumed and killed there again, then
        // cancelled by its user while no worker holds it; the sweep closes it.
        $stoppedConversation = $this->runStateConversation($fixture, 'Stopped task', 'web');
        $this->killedAtSecondStep($stoppedConversation);
        $stoppedRun = $this->latestRun($stoppedConversation);
        $this->resumedAndKilledAgain($stoppedConversation);
        $this->actingAs($fixture->user, 'api')
            ->postJson('/api/clarion-app/llm-client/conversation/'.$stoppedConversation->id.'/end')
            ->assertStatus(200);
        $this->assertSame([], $this->sweep($stoppedConversation), 'the sweep closes the cancelled task and resumes nothing');
        $stoppedRun = $this->latestRun($stoppedConversation);
        $this->assertSame('stopped_early', $stoppedRun->end_state);

        // 2. Killed at its second step, resumed and killed there again; its
        // lease then lapses with nobody renewing it.
        $interruptedConversation = $this->runStateConversation($fixture, 'Interrupted task', 'web');
        $this->killedAtSecondStep($interruptedConversation);
        $this->resumedAndKilledAgain($interruptedConversation);
        $this->travelPastLease($interruptedConversation);
        $interruptedRun = $this->latestRun($interruptedConversation);

        // 4. A Telegram task in progress, its worker alive: the progress job
        // posts its status message once the quiet period is over, and an
        // update falls due an edit interval later.
        $progressConversation = $this->runStateConversation($fixture, 'Task with a status message', 'telegram');
        $this->killedAtSecondStep($progressConversation);
        $progressRun = $this->latestRun($progressConversation);
        Carbon::setTestNow(Carbon::now()->addSeconds((int) config('llm-client.progress.quiet_period_seconds') + 1));
        dispatch_sync(new EmitRunProgressJob((string) $progressRun->id));
        $this->assertNotNull(DB::table('agent_run_status_messages')->where('run_id', $progressRun->id)->value('last_emitted_at'), 'the status message was posted');
        Carbon::setTestNow(Carbon::now()->addSeconds((int) config('llm-client.progress.edit_interval_seconds') + 1));

        $now = Carbon::now();
        $captureInstant = $now->format('Y-m-d H:i:s.u');
        $status = DB::table('agent_run_status_messages')->where('run_id', $progressRun->id)->sole();
        $this->assertSame('edit', $status->mode, 'the status message is edited in place');
        $this->assertTrue(Carbon::parse($status->last_emitted_at, 'UTC')->addSeconds((int) config('llm-client.progress.edit_interval_seconds'))->lessThanOrEqualTo($now), 'the status message is due for an update at the capture instant');
        $this->assertTrue(Carbon::parse($this->latestRun($interruptedConversation)->lease_expires_at, 'UTC')->lessThan($now), 'the interrupted task\'s lease has lapsed at the capture instant');
        $this->assertTrue(Carbon::parse($this->latestRun($progressConversation)->lease_expires_at, 'UTC')->greaterThan($now), 'the task with the status message is still held at the capture instant');
        $this->assertSame('pending', DB::table('agent_questions')->where('run_id', $pausedRun->id)->value('state'), 'the question is still pending at the capture instant');
        $runs = [
            'paused_on_web_question' => (string) $pausedRun->id,
            'interrupted' => (string) $interruptedRun->id,
            'stopped' => (string) $stoppedRun->id,
            'status_message_mid_run' => (string) $progressRun->id,
        ];


        return [
            'capture_instant' => $captureInstant,
            'user_id' => (string) $fixture->user->id,
            'runs' => $runs,
            'conversations' => [
                'paused_on_web_question' => (string) $questionConversation->id,
                'interrupted' => (string) $interruptedConversation->id,
                'stopped' => (string) $stoppedConversation->id,
                'status_message_mid_run' => (string) $progressConversation->id,
            ],
            'question_id' => (string) DB::table('agent_questions')->where('run_id', $runs['paused_on_web_question'])->value('id'),
        ];
    }

    /** A further conversation of the fixture user's, on the fixture server. */
    private function runStateConversation(object $fixture, string $title, string $channel): Conversation
    {
        return Conversation::create([
            'user_id' => $fixture->user->id,
            'server_id' => $fixture->server->id,
            'model' => 'gpt-4',
            'title' => $title,
            'channel' => $channel,
        ]);
    }

    /** A three-step task whose worker dies as its second step's first tool call is about to start. */
    private function killedAtSecondStep(Conversation $conversation): void
    {
        $this->script->steps = [];
        $this->script->cursor = 0;
        $this->scriptLedgerSteps(3);
        $this->killAt(
            fn () => $this->app->make(AgentLoopService::class)->run($conversation, 'Write three entries.'),
            'before_tool_started',
            3,
        );
        $run = $this->latestRun($conversation);
        $this->assertSame('in_progress', $run->end_state, 'precondition: the task was left in progress');
        $this->assertSame(1, (int) $run->checkpoint_version, 'precondition: a checkpointed task');
    }

    /** The sweep finds the dead task and queues its resume; the resuming worker dies at the same point. */
    private function resumedAndKilledAgain(Conversation $conversation): void
    {
        $jobs = $this->sweep($conversation);
        $this->assertCount(1, $jobs, 'the sweep queues one resume');
        $this->killAt(
            fn () => app(RunResumer::class)->resume($jobs[0]->runId, $jobs[0]->dispatchId, ResumeCaller::Background),
            'before_tool_started',
            1,
        );
        $this->assertSame('in_progress', $this->latestRun($conversation)->end_state, 'precondition: still in progress after the resume');
    }

    /** Play the dispatched streaming request $slot as one model turn that makes the given tool calls. */
    private function playStreamedTurn(int $slot, array $calls): void
    {
        $chunks = [];
        foreach (array_values($calls) as $index => $call) {
            $chunks[] = 'data: '.json_encode(['choices' => [[
                'delta' => ['tool_calls' => [[
                    'index' => $index,
                    'id' => $call['id'],
                    'type' => 'function',
                    'function' => ['name' => $call['name'], 'arguments' => $call['arguments']],
                ]]],
                'finish_reason' => null,
            ]]])."\n\n";
        }
        $chunks[] = 'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]])."\n\n";

        $stream = $this->stream();
        $stream->extractDispatchedJobs();
        $this->assertGreaterThan($slot, $stream->turnCount(), "streaming request #{$slot} was dispatched");
        $stream->setCurrentSlot($slot);
        $stream->emit($chunks);
        $stream->finish();
    }
}
