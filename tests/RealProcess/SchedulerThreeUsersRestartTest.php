<?php

namespace Tests\RealProcess;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S10: three users each have a long task running when the whole installation
 * is killed while the scheduler is inside the resume sweep, then started again.
 * Each task finishes in its own run with its own reply, and the sweep runs
 * again on the scheduler's normal cadence after the restart.
 */
#[Group('real-process')]
class SchedulerThreeUsersRestartTest extends RealProcessTestCase
{
    use ReadsLiveState;

    private const SWEEP = 'llm-client:resume-interrupted-runs';

    #[Test]
    public function three_users_tasks_finish_after_the_whole_installation_is_killed_inside_the_sweep(): void
    {
        $this->situation('S10', ['C134-5', 'D16']);
        $this->assertReady();

        $scenario = LiveScenario::new();
        foreach ([
            [0, [LiveScenario::ledgerWrite('c1', 1), LiveScenario::listApplications('a0')]],
            [1, [LiveScenario::listApplications('a1')]],
            [2, [LiveScenario::ledgerWrite('c2', 2), LiveScenario::listApplications('a2')]],
            [3, [LiveScenario::listApplications('a3')]],
            [4, [LiveScenario::ledgerWrite('c3', 3), LiveScenario::listApplications('a4')]],
        ] as [$turn, $calls]) {
            $scenario->rule(['assistant_tool_turns' => $turn], ['tool_calls' => $calls, 'chunk_delay_ms' => 100]);
        }
        $this->model->setScenario($scenario->helperAnswersAtOnce()->otherwise('The live task is complete.'));

        $this->live->start('web', 'worker:http', 'worker:default', 'cron');

        $conversations = [];
        $runs = [];
        foreach ([0, 1, 2] as $i) {
            $conversations[$i] = $this->makeConversation($i, "Live task {$i}");
            $this->assertSame(201, $this->clientFor($i)->startTask($conversations[$i]->id, "Do the live task for user {$i}.")->getStatusCode());
        }
        foreach ([0, 1, 2] as $i) {
            $runs[$i] = $this->waitForRun($conversations[$i]->id);
        }

        // Every task has begun work before the kill.
        $this->live->waitUntil(function () use ($runs) {
            $started = array_unique(array_column(array_filter($this->live->ledger(), fn ($l) => $l['mark'] === 'started'), 'run'));

            return count(array_intersect($started, array_map(fn ($r) => $r->id, $runs))) === 3;
        }, 60, 'every task has started its first write');

        // Wait until the scheduler's own sweep process is alive, then kill everything.
        $this->live->waitUntil(fn () => $this->sweepProcessAlive(), 60, 'a cron tick is inside ' . self::SWEEP, 0.01);
        $killedAt = microtime(true);
        $this->live->kill('cron'); // first: the sweep and its scheduler die before anything else
        $this->live->restartAll();
        $restartedAt = microtime(true);
        $this->recorder->observe('killed_inside_sweep', true);

        // D16: the sweep runs again. A sweep killed mid-run leaves its overlap lock, which lapses after one
        // minute (the lock's expiry is a whole number of minutes) and is measured from the kill. The sweep is
        // then due on the next tick, plus a few seconds for a process to start.
        $cadence = $this->liveTiming() === 'fast' ? 5 : 60;
        $lockLapse = 60;
        $sweptAgain = null;
        $this->live->waitUntil(function () use ($restartedAt, &$sweptAgain) {
            foreach ($this->live->commandStarts(self::SWEEP) as $at) {
                if ($at >= $restartedAt - 0.5) {
                    $sweptAgain = $at;

                    return true;
                }
            }

            return false;
        }, max(0.0, $lockLapse - ($restartedAt - $killedAt)) + $cadence + 5, "the resume sweep runs again once the killed run's lock has lapsed, plus one cadence");
        $this->assertLessThanOrEqual($killedAt + $lockLapse + $cadence + 5, $sweptAgain, 'the sweep ran again within the lock lapse plus one cadence of the kill');
        $this->recorder->observe('sweep_again_after_restart_s', round($sweptAgain - $restartedAt, 1));
        $this->recorder->observe('restart_after_kill_s', round($restartedAt - $killedAt, 1));

        // Each task finishes, in its own run. At shipped timing a task killed mid-step is taken over once its
        // lease (window plus the running-step grace) has lapsed and the sweep next runs.
        $recovery = $this->liveTiming() === 'fast' ? 0 : 300 + (int) config('llm-client.resume.lease_grace_seconds') + 60;
        foreach ([0, 1, 2] as $i) {
            $this->live->waitUntil(
                fn () => DB::table('agent_runs')->where('id', $runs[$i]->id)->value('end_state') !== 'in_progress',
                180 + $recovery,
                "user {$i}'s task finishes"
            );
        }

        $writes = [];
        foreach ($this->live->ledger() as $line) {
            $writes[$line['run'] . '/' . $line['call']][$line['mark']] = ($writes[$line['run'] . '/' . $line['call']][$line['mark']] ?? 0) + 1;
        }
        foreach ([0, 1, 2] as $i) {
            $id = $conversations[$i]->id;
            $row = DB::table('agent_runs')->where('id', $runs[$i]->id)->first();
            $this->assertSame('completed', $row->end_state, "user {$i}'s run completed");
            $this->assertSame(1, DB::table('agent_runs')->where('conversation_id', $id)->count(), "user {$i} has one run");
            $this->assertSame($this->users[$i]['id'], $row->user_id, "user {$i}'s run belongs to user {$i}");

            $closing = array_filter($this->agentReplies($id), fn ($m) => $m->content === 'The live task is complete.');
            $this->assertCount(1, $closing, "user {$i} got one closing reply in their own conversation");
            $this->assertSame(
                0,
                DB::table('messages')->where('conversation_id', $id)->where('run_id', '!=', $runs[$i]->id)->whereNotNull('run_id')->count(),
                "no message of another run is in user {$i}'s conversation"
            );
            foreach (['c1', 'c2', 'c3'] as $call) {
                $count = $writes[$runs[$i]->id . '/' . $call] ?? ['started' => 0, 'done' => 0];
                $this->assertLessThanOrEqual(1, $count['started'] ?? 0, "user {$i}: write {$call} started at most once");
                $this->assertLessThanOrEqual(1, $count['done'] ?? 0, "user {$i}: write {$call} done at most once");
            }
        }
    }

    /** Whether a process running the resume sweep command exists right now. */
    private function sweepProcessAlive(): bool
    {
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmd = @file_get_contents($file);
            if ($cmd !== false && str_contains($cmd, self::SWEEP) && str_contains($cmd, 'live-app.php')) {
                return true;
            }
        }

        return false;
    }
}
