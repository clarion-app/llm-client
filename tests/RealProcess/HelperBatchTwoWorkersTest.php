<?php

namespace Tests\RealProcess;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S7a and S7b: a batch of three helper tasks is carried by two real
 * `delegation-batches` workers, one of which is killed (S7a), or the batch
 * runs into the task's step ceiling (S7b).
 */
#[Group('real-process')]
class HelperBatchTwoWorkersTest extends RealProcessTestCase
{
    use ReadsLiveState;

    private const PARTS = ['A' => 'hA', 'B' => 'hB', 'C' => 'hC'];

    /**
     * The parent hands PART-A, PART-B and PART-C to its three helpers in one
     * turn. Each helper writes to the ledger (paired with a call that is not
     * `execute_operation`) after a slow model turn, then answers.
     */
    private function batchScenario(int $parentDelayMs = 0, int $helperDelayMs = 3000): LiveScenario
    {
        $calls = [];
        foreach (array_keys(self::PARTS) as $i => $part) {
            $calls[] = ['id' => 'd' . ($i + 1), 'name' => 'delegate_to_helper', 'arguments' => [
                'helper_agent_id' => $this->users[0]['helper_ids'][$i],
                'task' => "PART-{$part}: do your part of the live task.",
            ]];
        }

        $scenario = LiveScenario::new()
            ->rule(['helper_task' => false, 'assistant_tool_turns' => 0], ['tool_calls' => $calls, 'delay_ms' => $parentDelayMs]);
        foreach (self::PARTS as $part => $callId) {
            $scenario->rule(
                ['helper_task' => true, 'user_contains' => "PART-{$part}", 'assistant_tool_turns' => 0],
                ['tool_calls' => [LiveScenario::ledgerWrite($callId, 1), LiveScenario::listApplications("l{$callId}")], 'delay_ms' => $helperDelayMs],
                "helper-{$part}",
            );
        }

        return $scenario->helperAnswersAtOnce()->otherwise('The live task is complete.');
    }

    /** @return list<object> */
    private function members(string $conversationId): array
    {
        return DB::table('agent_delegations')->where('parent_conversation_id', $conversationId)->orderBy('started_at')->get()->all();
    }

    #[Test]
    public function one_worker_killed_mid_member(): void
    {
        $this->situation('S7a', ['C134-4']);
        $this->assertReady();
        $this->model->setScenario($this->batchScenario());

        $this->live->start('web', 'worker:http', 'worker:default', 'worker:delegation-batches', 'worker:delegation-batches#2', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);
        // The synchronous path is the one that hands work to helpers.
        $socket = $client->askAgentDetached('Do the live task.', $conversation->id);
        $run = $this->waitForRun($conversation->id);

        // Two workers, three members: both workers hold a member once two writes are in flight.
        $this->live->waitUntil(function () {
            $open = 0;
            foreach ($this->ledgerByCall() as $count) {
                $open += $count['started'] - $count['done'];
            }

            return $open >= 2;
        }, 60, 'two members are mid-write', 0.05);
        $killedAt = microtime(true);
        $this->live->kill('worker:delegation-batches');
        $inFlight = array_keys(array_filter($this->ledgerByCall(), fn ($c) => $c['started'] > $c['done']));
        $this->recorder->observe('in_flight_at_kill', $inFlight);

        $row = null;
        $this->live->waitUntil(function () use ($run, &$row) {
            $row = DB::table('agent_runs')->where('id', $run->id)->first();

            return $row->end_state !== 'in_progress';
        }, 150, 'the parent run ends', 0.5);
        $this->recorder->observe('parent_ended_after_s', round(microtime(true) - $killedAt, 1));
        $this->assertSame('completed', $row->end_state, 'the parent completed: ' . ($row->end_reason ?? ''));

        // One delegation per member, each finished, and the parent holds one result per call id.
        $members = $this->members($conversation->id);
        $this->assertCount(3, $members, 'one delegation row per member');
        $this->assertSame(['completed', 'completed', 'completed'], array_column($members, 'status'));
        $this->assertSame(['d1', 'd2', 'd3'], collect($members)->pluck('parent_tool_call_id')->sort()->values()->all(), 'one delegation per call id');

        $byCall = [];
        foreach ($this->messagesOf($conversation->id) as $m) {
            foreach ((json_decode((string) $m->tool_data, true) ?: [])['tool_results'] ?? [] as $result) {
                $byCall[$result['tool_call_id']] = ($byCall[$result['tool_call_id']] ?? 0) + 1;
                if (str_starts_with((string) $result['tool_call_id'], 'd')) {
                    $this->assertStringContainsString('success', (string) $result['content'], 'the result carries the helper\'s outcome');
                }
            }
        }
        $this->recorder->observe('parent_tool_results_by_call', $byCall);
        $answered = array_intersect_key($byCall, array_flip(['d1', 'd2', 'd3']));
        $this->assertSame(['d1' => 1, 'd2' => 1, 'd3' => 1], $answered, 'the parent received one result per call id');

        // No member's write ran twice; the interrupted one was not repeated.
        $calls = $this->ledgerByCall();
        $this->assertSame(['hA', 'hB', 'hC'], collect($calls)->keys()->intersect(['hA', 'hB', 'hC'])->sort()->values()->all());
        foreach (['hA', 'hB', 'hC'] as $call) {
            $this->assertLessThanOrEqual(1, $calls[$call]['started'], "{$call} started at most once");
            $this->assertLessThanOrEqual(1, $calls[$call]['done'], "{$call} done at most once");
        }
        $this->recorder->observe('ledger', $calls);

        $replies = $this->agentReplies($conversation->id);
        $this->assertStringEndsWith('The live task is complete.', end($replies)->content);
        $this->assertStringContainsString('work delegated to', end($replies)->content, 'the delegation is disclosed');
        $this->assertSame(1, DB::table('agent_runs')->where('conversation_id', $conversation->id)->count(), 'the parent ran once');
    }

    #[Test]
    public function batch_at_the_step_ceiling(): void
    {
        $this->situation('S7b', ['C133-3']);
        $this->assertReady();
        // The parent's first model turn is slow, so the ceiling is set while it is under way.
        $this->model->setScenario($this->batchScenario(4000, 1000));

        $this->live->start('web', 'worker:http', 'worker:default', 'worker:delegation-batches', 'worker:delegation-batches#2', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);
        $socket = $client->askAgentDetached('Do the live task.', $conversation->id);
        $run = $this->waitForRun($conversation->id);

        // The parent's step, then one first step for each of the three helpers.
        $max = 4;
        $patched = $client->budget($conversation->id, ['max_steps' => $max]);
        $this->assertSame(200, $patched->getStatusCode(), 'the ceiling was set: ' . $patched->getBody());

        $budget = fn () => DB::table('task_budgets')->where('root_conversation_id', $conversation->id)->first();
        $maxSeen = 0;
        $prompts = fn () => DB::table('agent_questions')->where('conversation_id', $conversation->id)->where('question', 'like', '%budget ceiling was reached%')->count();
        $deadline = microtime(true) + 120;
        $promptSeenAt = null;
        while (microtime(true) < $deadline) {
            $row = $budget();
            $this->assertNotNull($row);
            $maxSeen = max($maxSeen, (int) $row->steps_used);
            $this->assertLessThanOrEqual($max, (int) $row->steps_used, 'steps_used never passed the ceiling');
            if ($promptSeenAt === null && $prompts() >= 1) {
                $promptSeenAt = microtime(true);
            }
            // Let the workers settle for a while after the prompt, still watching.
            if ($promptSeenAt !== null && microtime(true) - $promptSeenAt > 12) {
                break;
            }
            usleep(250_000);
        }
        $this->assertNotNull($promptSeenAt, 'the ceiling prompt appeared');
        $row = $budget();
        $this->recorder->observe('max_steps_used_seen', $maxSeen);
        $this->recorder->observe('max_steps', (int) $row->max_steps);
        $this->recorder->observe('steps_used_at_end', (int) $row->steps_used);
        $this->assertSame($max, (int) $row->max_steps);
        $this->assertLessThanOrEqual($max, (int) $row->steps_used);
        $this->assertSame($max, $maxSeen, 'the batch landed on the ceiling');
        $this->assertSame(1, $prompts(), 'the ceiling prompt was posted once');

        $calls = $this->ledgerByCall();
        foreach ($calls as $call => $count) {
            $this->assertLessThanOrEqual(1, $count['started'], "{$call} started at most once");
            $this->assertLessThanOrEqual(1, $count['done'], "{$call} done at most once");
        }
        $this->assertCount(3, $this->members($conversation->id), 'one delegation row per member');
    }
}
