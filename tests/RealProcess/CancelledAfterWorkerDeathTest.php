<?php

namespace Tests\RealProcess;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LiveClient;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S12: the worker running a task dies mid-tool and stays down, the user ends
 * the conversation, and only the default worker and the scheduler come back.
 * The task is closed as cancelled by the resume sweep, never as abandoned.
 */
#[Group('real-process')]
class CancelledAfterWorkerDeathTest extends RealProcessTestCase
{
    use ReadsLiveState;

    #[Test]
    public function a_cancelled_task_whose_worker_died_is_closed_as_cancelled(): void
    {
        $this->situation('S12', ['G5']);
        $this->assertReady();
        $this->model->setScenario(
            LiveScenario::new()
                ->rule(['assistant_tool_turns' => 0], ['tool_calls' => [LiveScenario::ledgerWrite('c1', 1), LiveScenario::listApplications('a0')], 'chunk_delay_ms' => 100])
                ->rule(['assistant_tool_turns' => 1], ['tool_calls' => [LiveScenario::ledgerWrite('c2', 2), LiveScenario::listApplications('a1')], 'chunk_delay_ms' => 100])
                ->helperAnswersAtOnce()
                ->otherwise('The live task is complete.')
        );

        $this->live->start('web', 'worker:http', 'worker:default', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);

        $this->assertSame(201, $client->startTask($conversation->id, 'Do the live task.')->getStatusCode());
        $run = $this->waitForRun($conversation->id);

        // The worker dies in the middle of the second write and stays down.
        $this->live->waitForLedger('started', 'c2', 45);
        $this->live->kill('worker:http');
        $this->assertFalse($this->live->isRunning('worker:http'));

        $this->assertLessThan(300, $client->end($conversation->id)->getStatusCode(), 'ending the conversation was accepted');
        $endedAt = microtime(true);

        // Only the default worker and the scheduler come back.
        $this->live->restart('worker:default');
        $this->live->restart('cron');

        $seen = [];
        $this->live->waitUntil(function () use ($run, &$seen) {
            $state = (string) DB::table('agent_runs')->where('id', $run->id)->value('end_state');
            $seen[$state] = true;

            return $state !== 'in_progress';
        }, 90, 'the cancelled run is closed');
        $closedAfter = microtime(true) - $endedAt;
        $this->recorder->observe('closed_after_end_s', round($closedAfter, 1));

        $row = DB::table('agent_runs')->where('id', $run->id)->first();
        $this->assertSame('stopped_early', $row->end_state);
        $this->assertSame('This task was cancelled.', $row->end_reason);
        $this->assertNotNull($row->cancelled_at);

        // The abandonment sweep runs on every tick: give it several, and watch the state.
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $seen[(string) DB::table('agent_runs')->where('id', $run->id)->value('end_state')] = true;
            usleep(250_000);
        }
        $this->assertArrayNotHasKey('abandoned', $seen, 'the run was never closed as abandoned');
        $this->assertSame('stopped_early', DB::table('agent_runs')->where('id', $run->id)->value('end_state'));
        $this->assertSame(0, (int) DB::table('conversations')->where('id', $conversation->id)->value('is_processing'), 'the conversation was released');

        $progress = LiveClient::json($client->progress($run->id));
        $this->assertSame('cancelled', $progress['state'] ?? null, 'the progress endpoint reads cancelled');
        $this->assertSame('user_stopped', $progress['end_detail'] ?? null);

        $calls = $this->ledgerByCall();
        $this->assertSame(['started' => 1, 'done' => 0], $calls['c2'], 'the in-flight write was not repeated');
        $this->assertSame(['started' => 1, 'done' => 1], $calls['c1']);
        $this->assertSame(1, DB::table('agent_runs')->where('conversation_id', $conversation->id)->count(), 'no second run');
    }
}
