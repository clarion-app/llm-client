<?php

namespace Tests\RealProcess;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LiveClient;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S1 and S2: the worker that runs a streamed task is killed while an effectful
 * tool is part-way through, against real processes and a real database.
 */
#[Group('real-process')]
class WorkerKilledMidToolTest extends RealProcessTestCase
{
    use ReadsLiveState;

    private const WINDOW = 10;
    private const CADENCE = 5;
    private const LIVENESS = 2;

    /** Shipped timing is the production configuration: a 300 s window, a 60 s sweep cadence, a 30 s liveness stamp. */
    private function detectionWindow(): int
    {
        return $this->liveTiming() === 'fast' ? self::WINDOW : 300;
    }

    /** A running step's lease is its bound plus this grace; the fast installation sets it to 0. */
    private function leaseGrace(): int
    {
        return $this->liveTiming() === 'fast' ? 0 : (int) config('llm-client.resume.lease_grace_seconds');
    }

    private function cadence(): int
    {
        return $this->liveTiming() === 'fast' ? self::CADENCE : 60;
    }

    private function livenessInterval(): int
    {
        return $this->liveTiming() === 'fast' ? self::LIVENESS : 30;
    }

    /**
     * Six steps: three of them write to the ledger, and every tool step also
     * calls a tool that is not `execute_operation`, because a round made only
     * of successful `execute_operation` calls ends the task by design.
     */
    private function sixStepScenario(): LiveScenario
    {
        $step = fn (int $turn, array $calls) => ['when' => ['assistant_tool_turns' => $turn], 'reply' => ['tool_calls' => $calls, 'chunk_delay_ms' => 100]];
        $scenario = LiveScenario::new();
        foreach ([
            [0, [LiveScenario::ledgerWrite('c1', 1), LiveScenario::listApplications('a0')]],
            [1, [LiveScenario::listApplications('a1')]],
            [2, [LiveScenario::ledgerWrite('c2', 2), LiveScenario::listApplications('a2')]],
            [3, [LiveScenario::listApplications('a3')]],
            [4, [LiveScenario::ledgerWrite('c3', 3), LiveScenario::listApplications('a4')]],
        ] as [$turn, $calls]) {
            $rule = $step($turn, $calls);
            $scenario->rule($rule['when'], $rule['reply']);
        }

        return $scenario->helperAnswersAtOnce()->otherwise('The live task is complete.');
    }

    #[Test]
    public function worker_killed_mid_tool_resumes(): void
    {
        $this->situation('S1', ['C134-1', 'G4']);
        $this->assertReady();
        $this->model->setScenario($this->sixStepScenario());

        $this->live->start('web', 'worker:http', 'worker:default', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);

        $this->assertSame(201, $client->startTask($conversation->id, 'Do the live task.')->getStatusCode());
        $run = $this->waitForRun($conversation->id);

        // Kill the worker that runs the streamed step while the 2nd write is in flight.
        $this->live->waitForLedger('started', 'c2', 45);
        $killedAt = microtime(true);
        $this->live->kill('worker:http');
        usleep(2_000_000);
        $this->live->start('worker:http');

        $timeline = $this->watchProgress(
            $client,
            $run->id,
            fn (array $t) => in_array(end($t)['state'] ?? '', ['finished', 'failed', 'cancelled'], true),
            120 + $this->detectionWindow() + $this->leaseGrace() + $this->cadence(),
        );

        $states = $this->states($timeline);
        $interruptedAt = $this->firstSeen($timeline, 'interrupted', $killedAt);
        $this->assertNotNull($interruptedAt, 'progress showed interrupted. Saw: ' . implode(' > ', $states));
        $this->assertSame('finished', end($states), 'the task finished. Saw: ' . implode(' > ', $states));
        $this->assertContains('working', array_slice($states, array_search('interrupted', $states, true)), 'working again after interrupted. Saw: ' . implode(' > ', $states));

        // The resuming state lasts until the resumed worker's first write, which can be under a
        // poll interval, so the resume's own event corroborates it when the poll missed it.
        $resumeStarted = DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'resume_started')->get();
        $this->assertCount(1, $resumeStarted, 'the run resumed exactly once');
        $resumedAt = $this->unix($resumeStarted[0]->created_at);
        $this->recorder->observe('interrupted_seen_after_s', round($interruptedAt - $killedAt, 1));
        $this->recorder->observe('resumed_after_s', round($resumedAt - $killedAt, 1));
        $this->recorder->observe('resuming_seen_in_progress', in_array('resuming', $states, true));
        $this->recorder->observe('progress_states', $states);
        // Detection window plus the running-step lease grace plus one sweep interval, plus a few seconds for a queue pickup.
        $this->assertLessThanOrEqual($this->detectionWindow() + $this->leaseGrace() + $this->cadence() + 5, $resumedAt - $killedAt, 'resumed within the detection window plus the lease grace plus one cadence');

        // The run is one run, completed, resumed once.
        $row = DB::table('agent_runs')->where('id', $run->id)->first();
        $this->assertSame('completed', $row->end_state);
        $this->assertSame(1, (int) $row->resume_count);
        $this->assertSame(1, DB::table('agent_runs')->where('conversation_id', $conversation->id)->count(), 'no second run');

        // One assistant reply per step, and the last is the closing reply.
        $replies = $this->agentReplies($conversation->id);
        $this->assertCount(6, $replies, 'one assistant message per step: ' . json_encode(array_map(fn ($m) => substr($m->content, 0, 40), $replies)));
        $this->assertSame('The live task is complete.', end($replies)->content, 'the final reply was delivered');

        // The ledger: the in-flight write ran once and never again, no write ran twice.
        $calls = $this->ledgerByCall();
        foreach ($calls as $call => $count) {
            $this->assertLessThanOrEqual(1, $count['done'], "ledger done lines for {$call}");
            $this->assertLessThanOrEqual(1, $count['started'], "ledger started lines for {$call}");
        }
        $this->assertSame(['started' => 1, 'done' => 0], $calls['c2'], 'the in-flight write was started once and never repeated');
        $this->assertSame(['started' => 1, 'done' => 1], $calls['c1']);
        $this->assertSame(['started' => 1, 'done' => 1], $calls['c3']);

        // The outcome-unknown notice was posted once.
        $unknown = array_filter($this->notices($conversation->id), fn ($m) => str_contains($m->content, 'Those actions were not repeated'));
        $this->assertCount(1, $unknown, 'the outcome-unknown notice was posted once');

        // G4: the interrupted action closed at its last sign of life, not at resume time.
        $action = DB::table('agent_run_actions')->where('run_id', $run->id)->where('failure_reason', 'like', 'interrupted%')->first();
        $this->assertNotNull($action, 'the interrupted action is recorded as a failure');
        $endedAt = $this->unix($action->ended_at);
        $this->assertLessThanOrEqual($killedAt + $this->livenessInterval(), $endedAt, 'the interrupted action ended at its last sign of life, not at the resume');
        $this->recorder->observe('interrupted_action_ended_before_kill_plus_s', round($endedAt - $killedAt, 2));
    }

    #[Test]
    public function killed_again_during_its_own_recovery(): void
    {
        $this->situation('S2', ['C134-1']);
        $this->assertReady();
        $this->model->setScenario($this->sixStepScenario());

        $this->live->start('web', 'worker:http', 'worker:default', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);

        $this->assertSame(201, $client->startTask($conversation->id, 'Do the live task.')->getStatusCode());
        $run = $this->waitForRun($conversation->id);

        $this->live->waitForLedger('started', 'c2', 45);
        $this->live->kill('worker:http');
        usleep(2_000_000);
        $this->live->start('worker:http');

        // Each time the resume starts, kill the workers that carry it.
        $bound = (int) config('llm-client.resume.max_consecutive_interruptions', 3);
        $kills = 0;
        $closed = false;
        for ($attempt = 0; $attempt < $bound + 3 && !$closed; $attempt++) {
            $outcome = null;
            $this->live->waitUntil(function () use ($run, $bound, &$outcome) {
                $row = DB::table('agent_runs')->where('id', $run->id)->first(['end_state', 'resume_state', 'consecutive_interruptions']);
                if ($row->end_state !== 'in_progress') {
                    $outcome = 'closed';

                    return true;
                }
                // A resume that meets the bound only stops the task, so it is left to do that.
                if ($row->resume_state === 'resuming' && (int) $row->consecutive_interruptions < $bound) {
                    $outcome = 'resuming';

                    return true;
                }

                return false;
            }, 90, 'the run is resuming or closed', 0.02);

            if ($outcome === 'closed') {
                $closed = true;
                break;
            }
            $this->live->kill('worker:default');
            $this->live->kill('worker:http');
            $kills++;
            usleep(1_000_000);
            $this->live->start('worker:default', 'worker:http');

            // The killed resume leaves the state `resuming` until its lease lapses and the sweep
            // marks the run interrupted again; only then is the next resume a new one.
            $this->live->waitUntil(function () use ($run) {
                $row = DB::table('agent_runs')->where('id', $run->id)->first(['end_state', 'resume_state']);

                return $row->end_state !== 'in_progress' || $row->resume_state !== 'resuming';
            }, 60, 'the sweep detects the killed resume', 0.05);
        }
        if (!$closed) {
            $this->live->waitUntil(fn () => DB::table('agent_runs')->where('id', $run->id)->value('end_state') !== 'in_progress', 90, 'the run closes');
        }
        $this->recorder->observe('recovery_kills', $kills);
        $this->assertGreaterThanOrEqual(1, $kills, 'the recovery was killed at least once');

        $row = DB::table('agent_runs')->where('id', $run->id)->first();
        $this->assertSame('failed', $row->end_state, 'the task stopped');
        $this->assertSame(
            'This task was interrupted too many times in a row, so it stopped and will not be resumed automatically.',
            $row->end_reason,
        );

        // The run closes before its stop is recorded and reported, so wait for the record.
        $this->live->waitUntil(fn () => DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'stopped_unresumable')->exists(), 30, 'the stop is recorded');
        $stops = DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'stopped_unresumable')->get();
        $this->assertCount(1, $stops, 'stopped_unresumable was recorded once');
        $this->assertSame('repeated_interruption', json_decode((string) $stops[0]->payload, true)['reason_code'] ?? null);

        $this->assertCount(1, $this->notices($conversation->id, 'could_not_resume'), 'the "could not resume" report was posted once');
        $this->assertSame(0, (int) DB::table('conversations')->where('id', $conversation->id)->value('is_processing'), 'the conversation was released');

        $progress = LiveClient::json($client->progress($run->id));
        $this->assertSame('failed', $progress['state'] ?? null, 'the progress endpoint reads failed');

        $calls = $this->ledgerByCall();
        $this->assertSame(['started' => 1, 'done' => 0], $calls['c2'], 'the in-flight write was never repeated');
        foreach ($calls as $call => $count) {
            $this->assertLessThanOrEqual(1, $count['started'], "{$call} started at most once");
            $this->assertLessThanOrEqual(1, $count['done'], "{$call} done at most once");
        }
        $this->assertArrayNotHasKey('c3', $calls, 'the task did not get past the interrupted write');

        // Nothing more happens after the stop: no second report, no second stop.
        sleep(self::CADENCE + 2);
        $this->assertCount(1, $this->notices($conversation->id, 'could_not_resume'));
        $this->assertCount(1, DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'stopped_unresumable')->get());
    }
}
