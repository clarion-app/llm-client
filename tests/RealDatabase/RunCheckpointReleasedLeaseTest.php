<?php

namespace Tests\RealDatabase;

use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunLease;
use ClarionApp\LlmClient\Services\RunTraceRecorder;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\ResumeMode;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A streamed task's request opens the run, hands its lease off to the stream
 * job, and then opens the first step. That step write holds no lease (it was
 * just released) and must not change any column, so the engine reports no
 * changed rows. A passive guard that read "no changed rows" as "the lease was
 * lost" refused every streamed task's first step on MariaDB.
 */
#[Group('real-db')]
class RunCheckpointReleasedLeaseTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['agent_runs', 'agent_run_steps', 'agent_run_actions'];

    #[Test]
    public function the_first_step_of_a_streamed_run_opens_after_the_lease_was_handed_off(): void
    {
        $this->assertReady();
        $this->app['config']->set('llm-client.run_trace.enabled', true);

        $recorder = app(RunTraceRecorder::class);
        $runId = $recorder->openRun(RunKind::Interactive, (string) Str::uuid(), null, streamed: true);
        $this->assertNotNull($runId, 'fixture sanity: the real recorder opened a run');

        app(RunCheckpoint::class)->openRun($runId, ResumeMode::Stream, ResumeDriver::Root, []);
        app(RunLease::class)->handOff($runId);
        $this->assertNull(DB::table('agent_runs')->where('id', $runId)->value('lease_holder'), 'fixture sanity: the lease is released');

        $stepId = $recorder->openStep($runId);
        $this->assertNotNull($stepId);

        app(RunCheckpoint::class)->openStep($runId, $stepId, 1);

        $this->assertSame('open', DB::table('agent_run_steps')->where('id', $stepId)->value('checkpoint_state'), 'the step was checkpointed open');
        $this->assertNull(DB::table('agent_runs')->where('id', $runId)->value('lease_holder'), 'the write did not claim the released lease');
    }
}
