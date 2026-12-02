<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\Events\RunUpdated;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunLease;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\ResumeMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SeedsRunProgress;
use Tests\TestCase;

/**
 * The sign of life a running action leaves on its run: one write per
 * interval, by the worker that holds the run's lease, touching nothing but
 * agent_runs.last_alive_at, and never able to hurt the work it reports on.
 *
 * The runs are opened through the real RunCheckpoint (so the lease holder is
 * what production writes) or seeded with this process's lease nonce.
 */
class ActionLivenessTest extends TestCase
{
    use SeedsRunProgress;

    private string $userId = '11111111-1111-1111-1111-111111111111';

    private bool $databaseThrows = false;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-12 10:30:00.000000', 'UTC'));
        config([
            'llm-client.run_trace.enabled' => true,
            'llm-client.resume.enabled' => true,
            'llm-client.progress.liveness_interval_seconds' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        $this->databaseThrows = false;
        $this->clearProgressTables();
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function liveness(): ActionLiveness
    {
        return app(ActionLiveness::class);
    }

    /** A run this process holds the lease of, opened the way production opens one. */
    private function leasedRun(): string
    {
        $runId = $this->seedRun($this->userId);
        app(RunCheckpoint::class)->openRun($runId, ResumeMode::Sync, ResumeDriver::Root, []);
        $this->assertSame(app(RunLease::class)->nonce(), DB::table('agent_runs')->where('id', $runId)->value('lease_holder'), 'precondition: this process holds the lease');

        return $runId;
    }

    private function aliveAt(string $runId): ?string
    {
        $value = DB::table('agent_runs')->where('id', $runId)->value('last_alive_at');

        return $value === null ? null : (string) $value;
    }

    private function assertAliveAt(string $expected, string $runId, string $message = ''): void
    {
        $actual = $this->aliveAt($runId);
        $this->assertNotNull($actual, $message ?: 'the run carries a sign of life');
        $this->assertTrue(
            Carbon::parse($expected, 'UTC')->equalTo(Carbon::parse($actual, 'UTC')),
            ($message ?: 'last_alive_at')." expected {$expected}, got {$actual}",
        );
    }

    /** @return int how many UPDATEs of agent_runs the callback issued */
    private function countRunUpdates(callable $callback): int
    {
        $updates = 0;
        DB::listen(function ($query) use (&$updates) {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update "agent_runs"')) {
                $updates++;
            }
        });
        $callback();

        return $updates;
    }

    /** From now on every statement the default connection runs throws. */
    private function makeDatabaseThrow(): void
    {
        $this->databaseThrows = true;
        DB::connection()->beforeExecuting(function () {
            if ($this->databaseThrows) {
                throw new \RuntimeException('the database is unreachable (scripted)');
            }
        });
    }

    // ---------------------------------------------------------------
    // The write and its throttle
    // ---------------------------------------------------------------

    #[Test]
    public function a_beat_stamps_the_run_with_the_current_instant(): void
    {
        $runId = $this->leasedRun();

        $this->liveness()->beat($runId);

        $this->assertAliveAt('2026-10-12 10:30:00', $runId);
    }

    #[Test]
    public function a_beat_writes_at_most_once_per_interval_for_a_run(): void
    {
        $runId = $this->leasedRun();

        $writes = $this->countRunUpdates(function () use ($runId) {
            $this->liveness()->beat($runId);
            Carbon::setTestNow(Carbon::now()->addSeconds(10));
            $this->liveness()->beat($runId);
            Carbon::setTestNow(Carbon::now()->addSeconds(10));
            $this->liveness()->beat($runId);
        });

        $this->assertSame(1, $writes, 'three beats inside one interval are one write');
        $this->assertAliveAt('2026-10-12 10:30:00', $runId, 'the throttled beats left the first stamp alone');

        Carbon::setTestNow(Carbon::parse('2026-10-12 10:30:30', 'UTC'));
        $this->liveness()->beat($runId);

        $this->assertAliveAt('2026-10-12 10:30:30', $runId, 'a beat one interval later writes again');
    }

    #[Test]
    public function the_throttle_is_per_run(): void
    {
        $first = $this->leasedRun();
        $second = $this->leasedRun();

        $this->liveness()->beat($first);
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->liveness()->beat($second);

        $this->assertAliveAt('2026-10-12 10:30:00', $first);
        $this->assertAliveAt('2026-10-12 10:30:05', $second, 'the second run is not throttled by the first');
    }

    #[Test]
    public function the_interval_is_the_configured_one(): void
    {
        config(['llm-client.progress.liveness_interval_seconds' => 5]);
        $runId = $this->leasedRun();

        $this->liveness()->beat($runId);
        Carbon::setTestNow(Carbon::now()->addSeconds(6));
        $this->liveness()->beat($runId);

        $this->assertAliveAt('2026-10-12 10:30:06', $runId);
    }

    #[Test]
    public function the_throttle_memory_stays_bounded_over_many_runs(): void
    {
        $beaten = 6000;
        for ($i = 0; $i < $beaten; $i++) {
            $this->liveness()->beat(sprintf('00000000-0000-4000-8000-%012d', $i));
        }

        $held = 0;
        $object = $this->liveness();
        foreach ((new \ReflectionObject($object))->getProperties() as $property) {
            $property->setAccessible(true);
            $value = $property->isStatic() ? $property->getValue() : $property->getValue($object);
            if (is_array($value)) {
                $held += count($value);
            }
        }

        $this->assertLessThan($beaten, $held, 'the map of last writes does not grow with every run it ever saw');
    }

    // ---------------------------------------------------------------
    // Whose beat it is to write (M1)
    // ---------------------------------------------------------------

    #[Test]
    public function another_worker_holding_the_lease_gets_no_stamp(): void
    {
        $runId = $this->seedRun($this->userId, [
            'lease_holder' => '99999999-9999-9999-9999-999999999999',
            'lease_expires_at' => $this->stamp('2026-10-12 10:35:00'),
        ]);

        $writes = $this->countRunUpdates(fn () => $this->liveness()->beat($runId));

        $this->assertNull($this->aliveAt($runId), 'a superseded worker does not stamp the run');
        $this->assertSame(1, $writes, 'the guarded UPDATE ran and matched no row');
    }

    #[Test]
    public function a_run_with_no_lease_holder_gets_no_stamp(): void
    {
        $runId = $this->seedRun($this->userId, ['lease_holder' => null]);

        $this->liveness()->beat($runId);

        $this->assertNull($this->aliveAt($runId));
    }

    #[Test]
    public function a_terminal_run_gets_no_stamp(): void
    {
        $runId = $this->leasedRun();
        DB::table('agent_runs')->where('id', $runId)->update(['end_state' => 'completed', 'ended_at' => $this->stamp('2026-10-12 10:29:00')]);

        $this->liveness()->beat($runId);

        $this->assertNull($this->aliveAt($runId));
    }

    #[Test]
    public function a_run_opened_with_resume_disabled_gets_no_stamp(): void
    {
        // A stated limitation: with resume off nothing records the lease holder,
        // so no worker is ever the one entitled to stamp.
        config(['llm-client.resume.enabled' => false]);
        $runId = $this->seedRun($this->userId, ['checkpoint_version' => null, 'resume_mode' => null, 'resume_driver' => null, 'resume_state' => null]);
        app(RunCheckpoint::class)->openRun($runId, ResumeMode::Sync, ResumeDriver::Root, []);
        $this->assertNull(DB::table('agent_runs')->where('id', $runId)->value('lease_holder'), 'precondition: no lease holder was written');

        $this->liveness()->beat($runId);

        $this->assertNull($this->aliveAt($runId));
    }

    // ---------------------------------------------------------------
    // Not a checkpoint (M3)
    // ---------------------------------------------------------------

    #[Test]
    public function a_beat_changes_last_alive_at_and_nothing_else_on_the_run(): void
    {
        $runId = $this->leasedRun();
        $before = (array) DB::table('agent_runs')->where('id', $runId)->first();

        Carbon::setTestNow(Carbon::now()->addSeconds(45));
        $this->liveness()->beat($runId);

        $after = (array) DB::table('agent_runs')->where('id', $runId)->first();
        $changed = array_values(array_filter(array_keys($before), fn ($column) => ($before[$column] ?? null) !== ($after[$column] ?? null)));

        $this->assertSame(['last_alive_at'], $changed, 'only the sign of life moved');
        $this->assertSame($before['lease_expires_at'], $after['lease_expires_at'], 'the lease is not extended by a beat (M3)');
        $this->assertSame($before['last_progress_at'], $after['last_progress_at'], 'a beat is not progress');
        $this->assertSame($before['checkpoint'] ?? null, $after['checkpoint'] ?? null);
        $this->assertSame($before['resume_state'], $after['resume_state']);
        $this->assertSame($before['dispatch_id'], $after['dispatch_id']);
    }

    #[Test]
    public function a_beat_writes_no_step_action_event_or_budget_and_announces_nothing(): void
    {
        $runId = $this->leasedRun();
        Event::fake([RunUpdated::class]);
        $tables = ['agent_run_steps', 'agent_run_actions', 'agent_run_resume_events', 'task_budget_events', 'task_budgets', 'agent_questions'];
        $before = array_map(fn ($table) => DB::table($table)->count(), $tables);

        $this->liveness()->beat($runId);

        $this->assertSame($before, array_map(fn ($table) => DB::table($table)->count(), $tables), 'no row appeared in any ledger table');
        Event::assertNotDispatched(RunUpdated::class);
        $this->assertAliveAt('2026-10-12 10:30:00', $runId, 'the beat did write the stamp, so the checks above are not vacuous');
    }

    // ---------------------------------------------------------------
    // Never able to hurt the work (M4)
    // ---------------------------------------------------------------

    #[Test]
    public function a_beat_never_throws_when_the_database_throws(): void
    {
        $runId = $this->leasedRun();
        $this->makeDatabaseThrow();

        $this->liveness()->beat($runId);
        $this->liveness()->pulse();
        $this->liveness()->during($runId, fn () => $this->liveness()->pulse());

        $this->assertTrue(true, 'nothing escaped');
        $this->databaseThrows = false;
        $this->assertNull($this->aliveAt($runId), 'and nothing was written');
    }

    #[Test]
    public function during_returns_what_its_body_returns_when_the_database_throws(): void
    {
        $runId = $this->leasedRun();
        $this->makeDatabaseThrow();

        $result = $this->liveness()->during($runId, function () {
            $this->liveness()->pulse();

            return 'the tool result';
        });

        $this->assertSame('the tool result', $result);
    }

    #[Test]
    public function a_beat_is_skipped_inside_a_transaction(): void
    {
        $runId = $this->leasedRun();

        DB::beginTransaction();
        try {
            $this->liveness()->beat($runId);
            $inside = $this->aliveAt($runId);
        } finally {
            DB::rollBack();
        }

        $this->assertNull($inside, 'no write inside a transaction');

        $this->liveness()->beat($runId);
        $this->assertAliveAt('2026-10-12 10:30:00', $runId, 'a skipped beat did not use up the interval');
    }

    // ---------------------------------------------------------------
    // The stack (M5, M6)
    // ---------------------------------------------------------------

    #[Test]
    public function a_pulse_inside_during_stamps_the_run(): void
    {
        $runId = $this->leasedRun();

        $result = $this->liveness()->during($runId, function () {
            $this->liveness()->pulse();

            return 42;
        });

        $this->assertSame(42, $result, 'during() returns the body\'s value');
        $this->assertAliveAt('2026-10-12 10:30:00', $runId);
    }

    #[Test]
    public function a_pulse_outside_during_stamps_nothing(): void
    {
        $runId = $this->leasedRun();

        $this->liveness()->pulse();

        $this->assertNull($this->aliveAt($runId));
    }

    #[Test]
    public function the_stack_is_empty_after_during_exits_by_exception(): void
    {
        $runId = $this->leasedRun();

        try {
            $this->liveness()->during($runId, function () {
                throw new \LogicException('the tool failed');
            });
            $this->fail('the exception should have propagated');
        } catch (\LogicException $e) {
            $this->assertSame('the tool failed', $e->getMessage());
        }

        $this->liveness()->pulse();

        $this->assertNull($this->aliveAt($runId), 'a run an exception left behind would still be stamped (M5)');
    }

    #[Test]
    public function the_stack_is_not_carried_into_a_job_dispatched_from_inside_during(): void
    {
        $runId = $this->leasedRun();
        $carried = null;

        $this->liveness()->during($runId, function () use (&$carried) {
            // What a job dispatched here would carry: the dehydrated Context.
            $carried = json_encode(Context::dehydrate());
        });

        $this->assertIsString($carried);
        $this->assertStringNotContainsString($runId, $carried, 'the running action is not in Context (M6)');
    }

    #[Test]
    public function a_nested_during_stamps_both_runs(): void
    {
        $parent = $this->leasedRun();
        $helper = $this->leasedRun();

        $this->liveness()->during($parent, function () use ($helper) {
            $this->liveness()->during($helper, function () {
                $this->liveness()->pulse();
            });
        });

        $this->assertAliveAt('2026-10-12 10:30:00', $parent, 'the parent is beaten by its helper\'s activity');
        $this->assertAliveAt('2026-10-12 10:30:00', $helper);
    }

    #[Test]
    public function the_inner_run_leaves_the_stack_when_its_during_ends(): void
    {
        $parent = $this->leasedRun();
        $helper = $this->leasedRun();

        $this->liveness()->during($parent, function () use ($helper) {
            $this->liveness()->during($helper, fn () => null);
            Carbon::setTestNow(Carbon::now()->addSeconds(40));
            $this->liveness()->pulse();
        });

        $this->assertAliveAt('2026-10-12 10:30:40', $parent);
        $this->assertNull($this->aliveAt($helper), 'the helper has left the stack');
    }

    // ---------------------------------------------------------------
    // The HTTP option
    // ---------------------------------------------------------------

    #[Test]
    public function the_http_option_is_a_progress_callback_that_pulses(): void
    {
        $runId = $this->leasedRun();

        $this->liveness()->during($runId, function () {
            // A request made while a run is being served carries the callback curl calls.
            $options = $this->liveness()->httpOptions();

            $this->assertArrayHasKey('progress', $options);
            $this->assertIsCallable($options['progress']);
            $options['progress'](100, 10, 0, 0);
        });

        $this->assertAliveAt('2026-10-12 10:30:00', $runId, 'curl\'s progress callback is a sign of life');
    }

    #[Test]
    public function the_http_progress_callback_never_throws_when_the_database_throws(): void
    {
        $runId = $this->leasedRun();
        $this->makeDatabaseThrow();

        $this->liveness()->during($runId, function () {
            $options = $this->liveness()->httpOptions();
            $options['progress'](100, 10, 0, 0);
        });

        $this->assertTrue(true, 'a throw inside the callback would abort the transfer it reports on');
    }

    #[Test]
    public function the_run_row_model_still_reads_the_stamp_as_a_date(): void
    {
        $runId = $this->leasedRun();

        $this->liveness()->beat($runId);

        $this->assertInstanceOf(Carbon::class, AgentRun::findOrFail($runId)->last_alive_at);
    }
}
