<?php

namespace Tests\Feature\Progress;

use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Jobs\RunDelegationBatchMemberJob;
use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\DelegationService;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\HelperResumeJourneys;
use Tests\Integration\Harness\TaskBudgetHelperJourneys;

/**
 * A helper's work is its delegator's sign of life.
 *
 * A solo helper runs in the delegating worker's own process, so the HTTP call
 * its tool makes is a sign of life for the helper and for the parent waiting
 * on it. A parent waiting on a batch keeps its own run alive from the join
 * loop, and the task's progress names the helpers and shows the newest sign
 * of life among them.
 */
class HelperLivenessTest extends AssembledSystemTestCase
{
    use HelperResumeJourneys;
    use TaskBudgetHelperJourneys;

    private Agent $root;

    private Agent $helper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHelperJourney();
        $this->entryPath = 'sync';
        $this->fixtureWithModel();
        $this->root = $this->agent('root-agent');
        $this->helper = $this->agent('solo-helper');
        $this->assignHelper($this->root, $this->helper);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        Sleep::fake(false);
        $this->tearDownTaskBudgetJourney();
        parent::tearDown();
    }

    private function rootRun(Conversation $conversation, string $message): void
    {
        try {
            $this->app->make(AgentLoopService::class)->run($conversation, $message);
        } catch (\Throwable) {
            // The work that ran on past a simulated kill ends however it ends.
        }
    }

    private function delegationFor(Conversation $parent, Agent $helper): Delegation
    {
        return Delegation::where('parent_conversation_id', $parent->id)->where('helper_agent_id', $helper->id)->firstOrFail();
    }

    private function aliveAt(string $runId): ?Carbon
    {
        $value = DB::table('agent_runs')->where('id', $runId)->value('last_alive_at');

        return $value === null ? null : Carbon::parse((string) $value, 'UTC');
    }

    // ---------------------------------------------------------------
    // (a) a solo helper in the same process
    // ---------------------------------------------------------------

    #[Test]
    public function a_solo_helpers_tool_http_call_beats_the_helper_and_its_parent(): void
    {
        $this->scenario = 'helper_liveness_solo';
        $conversation = $this->rootConversation('sync', $this->root);
        $this->serveHelperTask('Write the note.', 'Helper note', 'Helper wrote the note.');
        $this->script()->toolRequests([$this->delegateCall('call_solo', $this->helper, 'Write the note.')]);
        $this->script()->finalAnswer('The helper wrote the note.');

        // While the helper's tool call is on the wire, run the progress callback the
        // production code put on that request (curl calls it about once a second).
        $seen = null;
        Http::fake(function ($request, array $options) use (&$seen, $conversation) {
            if (!str_contains($request->url(), '/notes')) {
                return null;
            }
            $progress = $options['progress'] ?? null;
            $beat = ['callback' => is_callable($progress)];
            if (is_callable($progress)) {
                $progress(0, 0, 0, 0);
            }
            $helperConversation = Conversation::where('channel', 'agent-delegation')->first();
            $helperRun = $helperConversation === null ? null : DB::table('agent_runs')->where('conversation_id', $helperConversation->id)->where('kind', 'interactive')->first();
            $parentRun = DB::table('agent_runs')->where('conversation_id', $conversation->id)->where('kind', 'interactive')->first();
            $beat['helper'] = $helperRun === null ? null : $this->aliveAt($helperRun->id)?->toJSON();
            $beat['parent'] = $parentRun === null ? null : $this->aliveAt($parentRun->id)?->toJSON();
            $beat['now'] = now()->toJSON();
            $seen = $beat;

            return null;
        });

        $this->rootRun($conversation, 'Ask the helper to write the note.');

        $this->assertNotNull($seen, 'precondition: the helper\'s tool call went out');
        $this->assertTrue($seen['callback'], 'the helper\'s tool request carries a progress callback');
        $this->assertNotNull($seen['helper'], 'the helper\'s own run was stamped');
        $this->assertNotNull($seen['parent'], 'and so was the parent\'s, which is blocked on the helper (nested during)');
        $this->assertTrue(Carbon::parse($seen['helper'])->equalTo(Carbon::parse($seen['now'])));
        $this->assertTrue(Carbon::parse($seen['parent'])->equalTo(Carbon::parse($seen['now'])));
    }

    // ---------------------------------------------------------------
    // (b) a batch the parent waits on
    // ---------------------------------------------------------------

    /** Three agents the root delegates a batch to, each served by its task. */
    private function threeMembers(): array
    {
        $members = [];
        foreach (['a' => 'Part A.', 'b' => 'Part B.', 'c' => 'Part C.'] as $key => $task) {
            $agent = $this->agent("member-{$key}");
            $this->assignHelper($this->root, $agent);
            $this->serveHelperTask($task, strtoupper($key).' note', strtoupper($key).' done.');
            $members[$key] = ['agent' => $agent, 'task' => $task, 'call' => "call_{$key}"];
        }

        return $members;
    }

    #[Test]
    public function a_parent_waiting_on_a_batch_is_alive_and_its_progress_names_the_helpers(): void
    {
        $this->scenario = 'helper_liveness_batch';
        $this->expectInterruptedRun = true;
        $this->bindInjector();
        Queue::fake([ResumeInterruptedRunJob::class, RunDelegationBatchMemberJob::class]);
        $conversation = $this->rootConversation('sync', $this->root);
        $members = $this->threeMembers();
        $this->script()->toolRequests(array_map(fn (array $m) => $this->delegateCall($m['call'], $m['agent'], $m['task']), array_values($members)));
        $this->script()->finalAnswer('All three parts are done.');

        $parentRunId = null;
        $started = null;
        $observed = [];
        $this->atEachJoinPoll(function (int $poll) use (&$parentRunId, &$started, &$observed, $members, $conversation) {
            $jobs = fn (string $key) => $this->memberJobsFor($this->delegationFor($conversation, $members[$key]['agent'])->id);
            if ($poll === 1) {
                $started = now()->copy();
                $parentRunId = $this->latestRun($conversation)->id;
                // Member b's worker dies after its first tool result is recorded; a finishes; c is never taken.
                $this->killTreeAt(fn () => $this->workMember($jobs('b')[0]), 'after_tool_recorded', 1);
                $this->workMember($jobs('a')[0]);
                $bRun = $this->runsOfConversation($this->delegationFor($conversation, $members['b']['agent'])->helper_conversation_id)[0];

                $observed['parent_column'] = $this->aliveAt($parentRunId)?->toJSON();
                // Take the parent's own beat away: what is left is what its helpers' records show.
                DB::table('agent_runs')->where('id', $parentRunId)->update(['last_alive_at' => null]);
                $observed['progress'] = app(RunProgressQuery::class)->forRun(AgentRun::findOrFail($parentRunId));
                $observed['b_last_progress_at'] = Carbon::parse((string) $bRun->last_progress_at, 'UTC')->toJSON();
            } elseif ($poll === 2) {
                $helperConversationId = $this->delegationFor($conversation, $members['b']['agent'])->helper_conversation_id;
                $lease = $this->runsOfConversation($helperConversationId)[0]->lease_expires_at;
                Carbon::setTestNow(Carbon::parse((string) $lease, 'UTC')->addSecond());
            } elseif ($poll === 3) {
                $beyond = $started->copy()->addSeconds((int) config('llm-client.delegation.max_seconds', 120) + DelegationService::JOIN_WAIT_GRACE_SECONDS + 10);
                if ($beyond->greaterThan(now())) {
                    Carbon::setTestNow($beyond);
                }
            } elseif ($poll === 4) {
                $resumeJobs = $jobs('b');
                $this->assertCount(2, $resumeJobs, 'b was dispatched once more, for its resume');
                $this->workMember($resumeJobs[1]);
            }
        });

        $this->rootRun($conversation, 'Do the three parts.');
        $this->assertNoListenerFailure();

        $this->assertNotNull($observed['parent_column'], 'the parent\'s own run was stamped by its wait on the batch (L7)');

        $activity = $observed['progress']['activity'];
        $this->assertSame('working', $observed['progress']['state'], 'waiting on helpers is working');
        $this->assertSame('waiting_on_helpers', $activity['kind']);
        $this->assertSame('1 of 3 helpers finished', $activity['label'], 'the progress names how many helpers are done');
        $this->assertSame(['kind' => 'helpers', 'completed' => 1, 'total' => 3, 'label' => '1 of 3 helpers finished'], $observed['progress']['structure']);
        $this->assertNotNull($activity['last_alive_at'], 'the parent shows a sign of life from its helpers alone');
        $this->assertTrue(
            Carbon::parse($activity['last_alive_at'])->equalTo(Carbon::parse($observed['b_last_progress_at'])),
            'it is the newest of the helpers\' own records (the stalled helper\'s last progress)',
        );
        $this->assertNull($activity['silent_since']);
    }
}
