<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\CheckpointedToolExecutor;
use ClarionApp\LlmClient\Services\RunCheckpoint;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use ClarionApp\LlmClient\Services\TaskProgressText;
use ClarionApp\LlmClient\ValueObjects\ResumeDriver;
use ClarionApp\LlmClient\ValueObjects\ResumeMode;
use ClarionApp\LlmClient\ValueObjects\StepRef;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SeedsRunProgress;
use Tests\TestCase;

/**
 * US2: one action that runs for twenty minutes still shows it is alive.
 *
 * A checkpointed root run whose one `codingWorkspace.runCommand` action lasts
 * "twenty minutes" (the clock is moved inside the action, with a sign of life
 * every thirty seconds, the way the HTTP client's progress callback would
 * give them). The action goes through the real CheckpointedToolExecutor, so
 * the lease extension that covers the action's bound is the one production
 * writes, and the interruption sweep is the real command.
 */
class LongSingleStepJourneyTest extends TestCase
{
    use SeedsRunProgress;

    private string $userId = '11111111-1111-1111-1111-111111111111';

    private const START = '2026-10-12 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::START, 'UTC'));
        config([
            'llm-client.run_trace.enabled' => true,
            'llm-client.resume.enabled' => true,
            'llm-client.coding_agent.command_timeout_seconds' => 1500,
            'llm-client.progress.liveness_interval_seconds' => 30,
            'llm-client.progress.silence_threshold_seconds' => 180,
        ]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->clearProgressTables();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array{0: string, 1: StepRef, 2: array<string, mixed>} run id, the step, the call */
    private function openRunWithOneCall(): array
    {
        $runId = $this->seedRun($this->userId, ['started_at' => $this->stamp(self::START)]);
        $stepId = (string) Str::uuid();
        DB::table('agent_run_steps')->insert([
            'id' => $stepId,
            'run_id' => $runId,
            'position' => 1,
            'started_at' => $this->stamp(self::START),
            'end_state' => 'in_progress',
        ]);
        $call = [
            'id' => 'call_long',
            'type' => 'function',
            'function' => [
                'name' => 'execute_operation',
                'arguments' => json_encode(['operationId' => AgentLoopService::CODING_WORKSPACE_RUN_COMMAND_OPERATION_ID, 'command' => 'make everything']),
            ],
        ];
        $checkpoint = app(RunCheckpoint::class);
        $checkpoint->openRun($runId, ResumeMode::Sync, ResumeDriver::Root, []);
        $checkpoint->openStep($runId, $stepId, 1);
        $checkpoint->recordModelResponse($stepId, '', [$call]);

        return [$runId, new StepRef($runId, $stepId, 1), $call];
    }

    /** @return array<string, mixed> */
    private function progress(string $runId): array
    {
        return app(RunProgressQuery::class)->forRun(AgentRun::findOrFail($runId));
    }

    /** The columns spec 134's detection reads, plus the step's checkpoint, as they are now. */
    private function detectionColumns(string $runId, string $stepId): array
    {
        $run = (array) DB::table('agent_runs')->where('id', $runId)->first();
        $step = (array) DB::table('agent_run_steps')->where('id', $stepId)->first();

        return [
            'checkpoint_version' => $run['checkpoint_version'],
            'resume_state' => $run['resume_state'],
            'last_progress_at' => $run['last_progress_at'],
            'lease_expires_at' => $run['lease_expires_at'],
            'lease_holder' => $run['lease_holder'],
            'dispatch_id' => $run['dispatch_id'],
            'consecutive_interruptions' => $run['consecutive_interruptions'],
            'step.checkpoint' => $step['checkpoint'],
            'step.checkpoint_state' => $step['checkpoint_state'],
        ];
    }

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('llm-client:resume-interrupted-runs'), 'the sweep ran');
    }

    /** One tool action of twenty minutes, run through the real funnel. */
    private function runTwentyMinuteAction(string $runId, StepRef $step, array $call, callable $inside): void
    {
        $conversation = new Conversation();
        app(CheckpointedToolExecutor::class)->execute($step, $call, function () use ($inside) {
            $inside();

            return json_encode(['status' => 'success']);
        }, null, $conversation);
    }

    // ---------------------------------------------------------------
    // AC1, AC2.1 and AC2.3: alive the whole time, nothing else moved
    // ---------------------------------------------------------------

    #[Test]
    public function a_twenty_minute_action_stays_visibly_alive_and_nothing_else_moves(): void
    {
        [$runId, $step, $call] = $this->openRunWithOneCall();
        $liveness = app(ActionLiveness::class);

        $afterC3 = null;
        $startedAt = null;
        $observations = [];

        $this->runTwentyMinuteAction($runId, $step, $call, function () use ($runId, $step, $liveness, &$afterC3, &$startedAt, &$observations) {
            $afterC3 = $this->detectionColumns($runId, $step->stepId);
            $startedAt = $this->progress($runId)['activity']['started_at'] ?? null;
            $this->assertNotNull($startedAt, 'precondition: the action has a start time once C3 is written');

            for ($half = 1; $half <= 40; $half++) {
                Carbon::setTestNow(now()->addSeconds(30));
                $liveness->pulse();

                if ($half % 2 === 0) {
                    $minutes = intdiv($half, 2);
                    $progress = $this->progress($runId);
                    $observations[$minutes] = [
                        'state' => $progress['state'],
                        'kind' => $progress['activity']['kind'] ?? null,
                        'label' => $progress['activity']['label'] ?? null,
                        'started_at' => $progress['activity']['started_at'] ?? null,
                        'last_alive_at' => $progress['activity']['last_alive_at'] ?? null,
                        'silent_since' => $progress['activity']['silent_since'],
                        'steps_completed' => $progress['steps_completed'],
                        'running_seconds' => Carbon::parse($startedAt)->diffInSeconds(now()),
                    ];
                    if (in_array($minutes, [5, 10, 15], true)) {
                        $this->sweep();
                        $observations[$minutes]['state_after_sweep'] = $this->progress($runId)['state'];
                    }
                }
            }
        });

        $this->assertCount(20, $observations);
        $previousRunning = -1;
        foreach ($observations as $minutes => $seen) {
            $this->assertSame('working', $seen['state'], "minute {$minutes}: working");
            $this->assertSame('running_tool', $seen['kind'], "minute {$minutes}: the action is named");
            $this->assertNotSame('', (string) $seen['label'], "minute {$minutes}: it has a label");
            $this->assertSame($startedAt, $seen['started_at'], "minute {$minutes}: the action's start does not move");
            $this->assertNotNull($seen['last_alive_at'], "minute {$minutes}: a sign of life is recorded");
            $this->assertLessThan(60, Carbon::parse($seen['last_alive_at'])->diffInSeconds(Carbon::parse(self::START)->addMinutes($minutes)), "minute {$minutes}: the sign of life is under a minute old");
            $this->assertNull($seen['silent_since'], "minute {$minutes}: not silent");
            $this->assertSame(0, $seen['steps_completed'], "minute {$minutes}: no step completed");
            $this->assertGreaterThan($previousRunning, $seen['running_seconds'], "minute {$minutes}: the running time grows");
            $previousRunning = $seen['running_seconds'];
        }
        foreach ([5, 10, 15] as $minutes) {
            $this->assertSame('working', $observations[$minutes]['state_after_sweep'], "the sweep at minute {$minutes} leaves the run working (AC2.3)");
        }
        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('agent_run_resume_events')->where('run_id', $runId)->where('kind', 'interrupted')->count(), 'no interruption was recorded');

        // Not a checkpoint: every column spec 134 reads is exactly as C3 left it (M2, M3).
        $this->assertSame($afterC3, $this->detectionColumns($runId, $step->stepId), 'beats are not checkpoints');
    }

    // ---------------------------------------------------------------
    // AC2.2: four silent minutes read as silence, never as a failure
    // ---------------------------------------------------------------

    #[Test]
    public function four_silent_minutes_set_silent_since_without_interruption_wording(): void
    {
        [$runId, $step, $call] = $this->openRunWithOneCall();
        $liveness = app(ActionLiveness::class);

        $before = null;
        $after = null;
        $summary = null;
        $lastBeat = null;

        $this->runTwentyMinuteAction($runId, $step, $call, function () use ($runId, $liveness, &$before, &$after, &$summary, &$lastBeat) {
            for ($half = 1; $half <= 40; $half++) {
                Carbon::setTestNow(now()->addSeconds(30));
                $liveness->pulse();
            }
            $lastBeat = now()->copy();
            $before = $this->progress($runId);

            // The command goes quiet: four minutes pass with no beat.
            Carbon::setTestNow(now()->addMinutes(4));
            $after = $this->progress($runId);
            $summary = app(TaskProgressText::class)->summary($after);
        });

        $this->assertNull($before['activity']['silent_since'], 'precondition: alive at minute 20');
        $this->assertSame('working', $after['state'], 'silence never changes the state (spec 134 detection is untouched)');
        $this->assertNotNull($after['activity']['silent_since'], 'four minutes without a sign of life is silence');
        $this->assertTrue($lastBeat->equalTo(Carbon::parse($after['activity']['silent_since'])), 'silence is counted from the last sign of life');
        $this->assertMatchesRegularExpression('/no sign of activity since/i', $summary);
        $this->assertDoesNotMatchRegularExpression('/interrupt|fail|error|stopp|lost|died|crash|stuck/i', $summary, 'a silent action is not described as a failure');
        $this->sweep();
        $this->assertSame('working', $this->progress($runId)['state'], 'and the sweep still leaves it working (the lease covers the action)');
    }
}
