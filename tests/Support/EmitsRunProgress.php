<?php

namespace Tests\Support;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ConversationChannelDelivery;
use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\ConversationChannelRegistry;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunLease;
use ClarionApp\LlmClient\Services\RunTraceRecorder;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fixtures for the tests that drive progress emission to a messaging
 * conversation through the queued job.
 *
 * A run is started in a messaging conversation, held by a worker's lease as in
 * production, and moved between states through the code that really moves a
 * task (the checkpoint's pause, the lease claim, closing the run). The clock
 * is frozen and moved with advance(); emit() runs the job the way a queue
 * worker does.
 */
trait EmitsRunProgress
{
    private const PROGRESS_DISPATCH = '10000000-0000-0000-0000-0000000000a1';

    private ?User $progressOwner = null;

    private ?Conversation $progressConversation = null;

    private ?string $openStepId = null;

    private function setUpProgress(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        config(['llm-client.run_trace.enabled' => true, 'llm-client.resume.enabled' => true]);
    }

    private function tearDownProgress(): void
    {
        foreach (['agent_run_status_messages', 'agent_questions', 'agent_delegations', 'agent_run_resume_events', 'agent_run_actions', 'agent_run_steps', 'agent_runs', 'messages', 'conversations'] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
        Carbon::setTestNow();
    }

    private function progressStamp(?Carbon $at = null): string
    {
        return ($at ?? Carbon::now())->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.u');
    }

    private function registerProgressAdapter(ConversationChannelDelivery $adapter): void
    {
        app(ConversationChannelRegistry::class)->register($adapter);
    }

    private function advance(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    /**
     * A run just started in a messaging conversation: one completed step, one
     * open step awaiting the model, held by this process's lease. `$run`
     * overrides columns of the run row.
     *
     * @param  array<string, mixed>  $run
     */
    private function startMessagingRun(array $run = [], string $channel = 'telegram'): string
    {
        $this->progressOwner ??= User::factory()->create();
        $this->progressConversation = Conversation::create([
            'user_id' => (string) $this->progressOwner->id,
            'title' => 'progress',
            'model' => 'gpt-test',
            'channel' => $channel,
            'is_processing' => true,
        ]);

        $runId = (string) Str::uuid();
        $started = $this->progressStamp();
        DB::table('agent_runs')->insert(array_merge([
            'id' => $runId,
            'kind' => 'interactive',
            'user_id' => (string) $this->progressOwner->id,
            'conversation_id' => $this->progressConversation->id,
            'started_at' => $started,
            'end_state' => 'in_progress',
            'checkpoint_version' => 1,
            'resume_mode' => 'sync',
            'resume_driver' => 'root',
            'resume_state' => 'working',
            'dispatch_id' => self::PROGRESS_DISPATCH,
            'consecutive_interruptions' => 0,
            'provider_attempts' => 0,
        ], $run));

        DB::table('agent_run_steps')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $runId, 'position' => 1, 'started_at' => $started,
            'ended_at' => $started, 'end_state' => 'completed', 'iteration' => 1, 'checkpoint_state' => 'committed',
        ]);
        $this->openStepId = (string) Str::uuid();
        DB::table('agent_run_steps')->insert([
            'id' => $this->openStepId, 'run_id' => $runId, 'position' => 2, 'started_at' => $started,
            'end_state' => 'in_progress', 'iteration' => 2, 'checkpoint_state' => 'open',
            'checkpoint' => json_encode(['v' => 1, 'iteration' => 2, 'model' => null, 'calls' => []]),
        ]);

        if ((array_key_exists('resume_driver', $run) ? $run['resume_driver'] : 'root') === 'root' && !array_key_exists('lease_holder', $run)) {
            $this->assertTrue(app(RunLease::class)->claim($runId, self::PROGRESS_DISPATCH)->won, 'precondition: a worker holds the run');
        }

        return $runId;
    }

    /** Run the emission job for the run the way a queue worker does. */
    private function emit(string $runId): void
    {
        dispatch_sync(new EmitRunProgressJob($runId));
    }

    private function statusRow(string $runId): ?object
    {
        return DB::table('agent_run_status_messages')->where('run_id', $runId)->first();
    }

    /** Bring the number of completed steps to `$total`, keeping the open step the newest. */
    private function setStepsCompleted(string $runId, int $total): void
    {
        $have = (int) DB::table('agent_run_steps')->where('run_id', $runId)->where('end_state', 'completed')->count();
        $add = $total - $have;
        if ($add <= 0) {
            return;
        }
        $open = DB::table('agent_run_steps')->where('id', $this->openStepId)->first();
        $first = (int) $open->position;
        DB::table('agent_run_steps')->where('id', $this->openStepId)->update(['position' => $first + $add]);
        $at = $this->progressStamp();
        for ($i = 0; $i < $add; $i++) {
            DB::table('agent_run_steps')->insert([
                'id' => (string) Str::uuid(), 'run_id' => $runId, 'position' => $first + $i, 'started_at' => $at,
                'ended_at' => $at, 'end_state' => 'completed', 'iteration' => $first + $i, 'checkpoint_state' => 'committed',
            ]);
        }
    }

    /** The task pauses for the user (the checkpoint's own pause), with or without a pending question. */
    private function pauseForUser(string $runId, bool $withQuestion = true): void
    {
        app(RunCheckpoint::class)->markPaused($runId, $this->openStepId, null);
        if ($withQuestion) {
            $conversationId = (string) $this->progressConversation->id;
            DB::table('agent_questions')->insert([
                'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'user_id' => (string) $this->progressOwner->id,
                'pending_conversation_id' => $conversationId, 'run_id' => $runId, 'paused_message_id' => (string) Str::uuid(),
                'tool_call_id' => 'call_q', 'channel' => (string) $this->progressConversation->channel, 'resume_mode' => 'sync',
                'question' => 'Which file?', 'choices' => json_encode([]), 'state' => 'pending',
                'asked_at' => $this->progressStamp(), 'expires_at' => $this->progressStamp(Carbon::now()->addDay()),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** The paused task is picked up again by its resumer's lease claim. */
    private function resumeFromPause(string $runId): void
    {
        DB::table('agent_questions')->where('run_id', $runId)->update(['state' => 'answered']);
        $this->assertTrue(app(RunLease::class)->claim($runId, self::PROGRESS_DISPATCH)->won, 'precondition: the resumer claimed the paused run');
    }

    private function finishRun(string $runId): void
    {
        app(RunTraceRecorder::class)->closeRun($runId, RunEndState::Completed);
    }

    private function failRun(string $runId): void
    {
        app(RunTraceRecorder::class)->closeRun($runId, RunEndState::Failed, 'the model service refused the request');
    }

    private function firstLine(string $text): string
    {
        return explode("\n", $text)[0];
    }
}
