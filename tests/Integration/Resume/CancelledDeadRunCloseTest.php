<?php

namespace Tests\Integration\Resume;

use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\TaskResumeText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\DrivesDatabaseQueue;
use Tests\Integration\Harness\InterruptedRunJourneys;

/**
 * A task the user cancelled whose worker then died is closed as cancelled,
 * whichever sweep reaches it first. It is never written `abandoned`, and a
 * task whose worker is still alive is left to that worker.
 *
 * Every journey runs a real task, kills it at a wired point (the tables put
 * back as the kill left them), cancels it through the real end-conversation
 * endpoint, moves the clock, and runs the real sweep commands onto a database
 * queue with a real `queue:work --once` for whatever they queue.
 */
class CancelledDeadRunCloseTest extends AssembledSystemTestCase
{
    use DrivesDatabaseQueue;
    use InterruptedRunJourneys;

    private const START = '2026-12-02 10:00:00';

    private int $scripted = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scenario = 'cancelled_dead_run_close';
        $this->expectInterruptedRun = true;
        Carbon::setTestNow(Carbon::parse(self::START, 'UTC'));
        $this->setupLedgerJourney();
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        parent::tearDown();
    }

    /** A task, killed before its first tool call started: its worker is gone. */
    private function interruptedTask(?Conversation $conversation = null): Conversation
    {
        $conversation ??= $this->syncConversation();
        $this->scripted++;
        $this->script()
            ->toolRequests([['id' => "call_write_{$this->scripted}", 'name' => 'execute_operation', 'arguments' => ['operationId' => 'ledger.write']]])
            ->usage(...self::USAGE);
        $this->killAt(
            fn () => $this->app->make(AgentLoopService::class)->run($conversation, 'Write to the ledger.'),
            'before_tool_started',
            1,
        );
        $run = $this->latestRun($conversation);
        $this->assertSame('in_progress', $run->end_state, 'precondition: the task was left in progress');
        $this->assertSame(1, (int) $run->checkpoint_version, 'precondition: a checkpointed run');

        return $conversation;
    }

    private function anotherConversation(): Conversation
    {
        $fixture = $this->fixture();

        return Conversation::create([
            'id' => (string) Str::uuid(),
            'user_id' => $fixture->user->id,
            'server_id' => $fixture->server->id,
            'model' => 'gpt-4',
            'title' => 'Another Conversation',
        ]);
    }

    /** The user ends the conversation, through the real endpoint. */
    private function cancel(Conversation $conversation): void
    {
        $this->actingAs($this->fixture()->user, 'api')
            ->postJson('/api/clarion-app/llm-client/conversation/'.$conversation->id.'/end')
            ->assertStatus(200);
        $this->assertNotNull($this->latestRun($conversation)->cancelled_at, 'precondition: the run is marked cancelled');
    }

    private function leaseOf(Conversation $conversation): Carbon
    {
        return Carbon::parse($this->latestRun($conversation)->lease_expires_at, 'UTC');
    }

    /** Move the clock $seconds past the latest lease of any run. */
    private function clockPastLeases(int $seconds = 1): void
    {
        Carbon::setTestNow(Carbon::parse(DB::table('agent_runs')->max('lease_expires_at'), 'UTC')->addSeconds($seconds));
    }

    private function resumeSweep(): string
    {
        $printed = $this->runCommandOnDatabaseQueue('llm-client:resume-interrupted-runs');
        $this->workDatabaseQueueUntilDone(ResumeInterruptedRunJob::class, (string) config('llm-client.resume.queue', 'default'));

        return $printed;
    }

    private function abandonmentSweep(): string
    {
        return $this->runCommandOnDatabaseQueue('llm-client:resolve-abandoned-runs');
    }

    /** The abandonment sweep takes a run after its lease, too, has been lapsed for the whole threshold. */
    private function pastAbandonment(): void
    {
        $lastLease = Carbon::parse(DB::table('agent_runs')->max('lease_expires_at'), 'UTC');
        Carbon::setTestNow($lastLease->addMinutes((int) config('llm-client.run_trace.abandonment_minutes', 60) + 1));
    }

    private function assertClosedAsCancelled(Conversation $conversation, string $by): void
    {
        $run = $this->latestRun($conversation);
        $this->assertSame('stopped_early', $run->end_state, "{$by}: a cancelled task whose worker died is closed stopped_early, not left open or abandoned");
        $this->assertSame(app(TaskResumeText::class)->cancelledReason(), $run->end_reason, "{$by}: the end reason names the cancellation");
        $this->assertSame(
            1,
            DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'resume_refused_cancelled')->count(),
            "{$by}: one resume_refused_cancelled event is recorded",
        );
        $this->assertSame(
            0,
            DB::table('agent_run_steps')->where('run_id', $run->id)->where('end_state', 'in_progress')->count(),
            "{$by}: no step is left open",
        );
        $this->assertFalse((bool) Conversation::withTrashed()->whereKey($conversation->id)->value('is_processing'), "{$by}: the conversation is released");
        $task = DB::table('task_budgets')->where('root_run_id', $run->id)->first();
        $this->assertNotNull($task, "{$by}: the run has a task budget");
        $this->assertSame('ended', $task->state, "{$by}: the task budget is closed with the run");
        $this->assertSame('stopped_early', $task->end_reason);
        $this->assertSame(0, DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'resume_started')->count(), "{$by}: the task was not resumed");
        $this->assertSame(0, $this->effectLedger->count('ledger.write'), "{$by}: nothing ran");
    }

    // ---------------------------------------------------------------
    // Either sweep closes it, as cancelled
    // ---------------------------------------------------------------

    #[Test]
    public function r5a_the_resume_sweep_closes_a_cancelled_dead_run_as_cancelled(): void
    {
        $conversation = $this->interruptedTask();
        $this->cancel($conversation);
        $this->clockPastLeases();

        $this->resumeSweep();

        $this->assertClosedAsCancelled($conversation, 'the resume sweep');
    }

    #[Test]
    public function r5b_the_abandonment_sweep_closes_it_as_cancelled_too(): void
    {
        $conversation = $this->interruptedTask();
        $this->cancel($conversation);
        $this->pastAbandonment();
        $this->assertTrue($this->leaseOf($conversation)->lessThan(now()), 'precondition: the worker\'s lease lapsed long ago');

        $this->abandonmentSweep();

        $this->assertClosedAsCancelled($conversation, 'the abandonment sweep');
    }

    #[Test]
    public function r5c_a_cancel_stamped_while_the_lease_is_live_then_the_worker_dies(): void
    {
        $conversation = $this->interruptedTask();
        $this->assertTrue($this->leaseOf($conversation)->greaterThan(now()), 'precondition: the worker\'s lease is live when the user cancels');
        $this->cancel($conversation);
        $this->assertSame('in_progress', $this->latestRun($conversation)->end_state);

        // While the lease is live a sweep leaves the task to its worker.
        $this->resumeSweep();
        $this->assertSame('in_progress', $this->latestRun($conversation)->end_state, 'a live worker keeps its task');

        // The worker dies: its lease lapses with nobody renewing it.
        $this->clockPastLeases();
        $this->resumeSweep();

        $this->assertClosedAsCancelled($conversation, 'the next sweep');
        $runId = $this->latestRun($conversation)->id;
        $progress = $this->actingAs($this->fixture()->user, 'api')
            ->getJson("/api/clarion-app/llm-client/agent-runs/{$runId}/progress")
            ->assertStatus(200)
            ->json();
        $this->assertSame('cancelled', $progress['state'], 'the progress view reads cancelled');
        $this->assertSame('stopped_early', DB::table('agent_runs')->where('id', $runId)->value('end_state'), 'and so does the row');
    }

    // ---------------------------------------------------------------
    // Guards
    // ---------------------------------------------------------------

    #[Test]
    public function r5d_a_live_lease_with_cancelled_at_is_left_to_its_worker(): void
    {
        $conversation = $this->interruptedTask();
        $this->cancel($conversation);
        $this->pastAbandonment();
        // The worker is alive: it keeps renewing its lease, however long the task is silent.
        DB::table('agent_runs')->where('conversation_id', $conversation->id)->update(['lease_expires_at' => now()->addHour()->format('Y-m-d H:i:s.u')]);

        $this->abandonmentSweep();
        $this->resumeSweep();

        $run = $this->latestRun($conversation);
        $this->assertSame('in_progress', $run->end_state, 'neither sweep closes a task whose worker is alive');
        $this->assertNotNull($run->cancelled_at, 'it stays cancelled: its worker stops at its next boundary');
        $this->assertSame(0, DB::table('agent_run_resume_events')->where('run_id', $run->id)->count(), 'and nothing was recorded against it');
    }

    #[Test]
    public function no_cancelled_run_is_ever_written_abandoned(): void
    {
        // A: cancelled, worker dead. B: not cancelled, worker dead. C: cancelled, worker alive.
        $a = $this->interruptedTask();
        $b = $this->interruptedTask($this->anotherConversation());
        $c = $this->interruptedTask($this->anotherConversation());
        $this->cancel($a);
        $this->cancel($c);
        $this->pastAbandonment();
        DB::table('agent_runs')->where('conversation_id', $c->id)->update(['lease_expires_at' => now()->addHour()->format('Y-m-d H:i:s.u')]);

        $this->abandonmentSweep();
        $this->resumeSweep();

        $this->assertSame(
            [],
            DB::table('agent_runs')->whereNotNull('cancelled_at')->where('end_state', 'abandoned')->pluck('id')->all(),
            'no run that was cancelled is written abandoned',
        );
        $this->assertClosedAsCancelled($a, 'the cancelled dead run');
        $this->assertSame('abandoned', $this->latestRun($b)->end_state, 'a task nobody cancelled and nobody works is still abandoned, as before');
        $this->assertSame('in_progress', $this->latestRun($c)->end_state, 'the cancelled task of a live worker is left alone');
    }
}
