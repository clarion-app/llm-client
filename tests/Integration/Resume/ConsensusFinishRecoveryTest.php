<?php

namespace Tests\Integration\Resume;

use ClarionApp\LlmClient\Contracts\FaultInjector;
use ClarionApp\LlmClient\Jobs\ResumeConsensusRequestJob;
use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Jobs\RunDelegationBatchMemberJob;
use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\ConsensusRequest;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Delegation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Models\RoleAssignment;
use ClarionApp\LlmClient\Models\TaskBudget;
use ClarionApp\LlmClient\Services\ConsensusService;
use ClarionApp\LlmClient\Services\TaskResumeText;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\CapturedPayload;
use Tests\Integration\Harness\HelperResumeJourneys;
use Tests\Integration\Harness\LaneRule;
use Tests\Integration\Harness\RequestLane;
use Tests\Integration\Harness\ResponseScript;
use Tests\Support\InjectedFault;

/**
 * A multi-opinion request whose own process died is finished exactly once,
 * whatever moment the process died at, and a request whose process is alive
 * is never taken over.
 *
 * Every journey builds the request through the real HTTP entry point, makes
 * its process "die" (the tables are put back as the death left them), then
 * drives the real sweep command and a real `queue:work --once` on a database
 * queue. Nothing here calls a resume handler on its own.
 */
class ConsensusFinishRecoveryTest extends AssembledSystemTestCase
{
    use HelperResumeJourneys;

    private const QUESTION = 'What is the answer?';

    private const ANSWER = 'The answer is 42.';

    private const JUDGE_OPENING = 'You are reconciling several independent contributors';

    private Agent $coordinator;

    /** @var array<string, Agent> */
    private array $contributors = [];

    private bool $realQueue = false;

    private int $judgeCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHelperJourney();
        $this->entryPath = 'sync';
        $this->fixtureWithModel();
        $this->coordinator = $this->agent('coordinator');
        foreach (['a', 'b', 'c'] as $key) {
            $this->contributors[$key] = $this->agent("contributor-{$key}");
            $this->assignHelper($this->coordinator, $this->contributors[$key]);
            $this->serveHelperTask(self::QUESTION, strtoupper($key).' note', self::ANSWER, "contributor-{$key}");
        }
        RoleAssignment::create([
            'role' => 'judge', 'user_id' => RoleAssignment::INSTALLATION_SCOPE_ID,
            'server_id' => $this->fixture()->server->id, 'model' => 'gpt-4',
        ]);
        $this->expectInterruptedRun = true;
        $this->bindInjector();
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        $this->tearDownTaskBudgetJourney();
        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // The regressions
    // -----------------------------------------------------------------

    #[Test]
    public function r1a_an_expired_lease_after_the_batch_is_named_is_recovered_once(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $this->scriptJudge();
        $request = $this->requestOfADeadProcess($conversation);
        $this->shapeAsFinishedByADeadHolder($request);
        $before = $this->workDone();

        $out = $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), "the sweep hands the stalled request to one job (sweep said: {$out})");
        $this->workOnce();

        $this->assertAnsweredOnce($conversation, $request, $before);
        $this->assertSame(1, $this->judgeRequests(), 'the answers were reconciled once');

        // Later sweeps find nothing more to do.
        $this->moveClock(3600);
        $this->runSweep();
        $this->assertSame(0, $this->queuedResumeJobs(), 'a finished request is not handed over again');
    }

    #[Test]
    public function r1b_a_pre_upgrade_request_with_its_batch_never_named_is_recovered(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $this->scriptJudge();
        $request = $this->requestOfADeadProcess($conversation);
        // The row as a request created before the lease existed is: no holder, no lease, no batch named.
        DB::table('consensus_requests')->where('id', $request->id)->update(['finish_holder' => null, 'finish_lease_expires_at' => null, 'finish_attempts' => 0, 'batch_id' => null]);
        $before = $this->workDone();

        $join = (int) config('llm-client.delegation.max_seconds', 120) + \ClarionApp\LlmClient\Services\DelegationService::JOIN_WAIT_GRACE_SECONDS;
        $window = (int) config('llm-client.resume.detection_window_seconds', 300);
        $this->moveClock($join + $window + 1);

        $out = $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), "the sweep hands the old request to one job (sweep said: {$out})");
        $this->workOnce();

        $this->assertAnsweredOnce($conversation, $request, $before);
        $this->assertSame(1, $this->judgeRequests(), 'the finished contributors\' results were reused and reconciled once');
    }

    #[Test]
    public function r1d_the_bound_ends_the_request_failed_with_a_report(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $request = $this->requestOfADeadProcess($conversation);
        $this->shapeAsFinishedByADeadHolder($request);
        $before = $this->workDone();
        $max = (int) config('llm-client.resume.max_consecutive_interruptions', 3);

        // Each finisher is taken over, then dies without writing anything.
        for ($expiry = 1; $expiry <= $max; $expiry++) {
            $this->moveClock($this->leaseSeconds() + 1);
            $out = $this->runSweep();
            $this->assertSame(1, $this->queuedResumeJobs(), "expiry {$expiry}: the stalled request is handed to one job (sweep said: {$out})");
            $this->assertSame($expiry, (int) ConsensusRequest::find($request->id)->finish_attempts, "expiry {$expiry}: the attempt is counted");
            DB::table('jobs')->delete();
        }

        // The next one is over the bound: the request ends with a report.
        $this->moveClock($this->leaseSeconds() + 1);
        $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), 'the request over the bound is still handed to one job, which ends it');
        $this->ledger->expect('ResumeConsensusRequestJob:*');
        $this->workOnce();

        $request = ConsensusRequest::find($request->id);
        $this->assertSame('failed', $request->status);
        $this->assertNotNull($request->completed_at);
        $this->assertStringContainsString('could not be finished after repeated interruptions', (string) $request->failure_reason);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $request->failure_reason), 'the reason fits its column');
        $report = app(TaskResumeText::class)->consensusRequestNotAnswered();
        $this->assertCount(1, Message::where('conversation_id', $conversation->id)->where('content', $report)->get(), 'the report is posted once');
        $this->assertSame(1, count(array_keys($this->telegram->textsFor($conversation->id), $report, true)), 'and delivered once');
        $this->assertSame('ended', TaskBudget::where('scope', TaskBudget::SCOPE_CONSENSUS)->firstOrFail()->state->value, 'the request\'s task ended with it');
        $this->assertSame($before, $this->workDone(), 'no contributor ran again');

        $this->moveClock(3600);
        $this->runSweep();
        $this->assertSame(0, $this->queuedResumeJobs(), 'nothing is dispatched for it afterwards');
    }

    #[Test]
    public function r1e_the_fallback_path_killed_after_its_claim_is_recovered_once(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $solo = $this->agent('solo-coordinator');
        $this->assignHelper($solo, $this->contributors['a']);
        $conversation = $this->rootConversation('sync', $solo);

        // The request's process dies while its one contributor is working.
        $this->killTreeAt(fn () => $this->postRequest($conversation), 'after_tool_recorded', 1);
        $request = ConsensusRequest::firstOrFail();
        $this->assertSame('single_contributor_fallback', $request->status, 'precondition');
        $this->assertNull($request->completed_at, 'precondition');

        // The first recovery claims the request and dies before posting the answer.
        $armed = true;
        Message::creating(function (Message $message) use (&$armed, $conversation) {
            if ($armed && $message->role === 'assistant' && $message->user === 'Clarion' && $message->conversation_id === $conversation->id) {
                $armed = false;
                throw new InjectedFault('the recovery died before posting the answer');
            }
        });
        $out = $this->runSweep(pastAllLeases: true);
        $this->assertSame(1, $this->queuedResumeJobs(), "the sweep hands the request to one job (sweep said: {$out})");
        $this->ledger->expect('ResumeConsensusRequestJob:*');
        $this->workOnce();
        $this->assertFalse($armed, 'the first recovery reached the answer and died there');
        $this->assertSame(0, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count(), 'precondition: no answer yet');

        // Once its claim has lapsed, a second recovery finishes the request, once.
        $this->moveClock($this->leaseSeconds() + 1);
        $out = $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), "the sweep hands the half-finished request to one job again (sweep said: {$out})");
        $this->workOnce();

        $request = ConsensusRequest::find($request->id);
        $this->assertNotNull($request->completed_at, 'the request is finished');
        $this->assertNotNull($request->answer_message_id, 'with an answer');
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count(), 'posted once');
        $this->assertSame(1, count(array_keys($this->telegram->textsFor($conversation->id), self::ANSWER, true)), 'delivered once');
        $this->assertSame(['A note'], $this->storedNotes(), 'the contributor\'s effect fired once');
        $this->assertSame('completed', TaskBudget::where('scope', TaskBudget::SCOPE_CONSENSUS)->firstOrFail()->state->value);

        $this->moveClock(3600);
        $this->runSweep();
        $this->assertSame(0, $this->queuedResumeJobs(), 'nothing more is dispatched');
    }

    /**
     * SC-003 ("wherever in the request it died") and FR-002: a request whose
     * process died after creating it and before asking any contributor has
     * nothing to resume. Its first recovery ends it with the report and ends
     * its task, rather than leaving it to lapse until the interruption bound.
     */
    #[Test]
    public function a_process_that_dies_before_asking_any_contributor_ends_the_request_at_its_first_recovery(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $request = $this->requestOfAProcessDeadBeforeAnyContributor($conversation);

        $this->moveClock($this->leaseSeconds() + 30);
        $out = $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), "the sweep hands the request to one job (sweep said: {$out})");
        $this->ledger->expect('ConsensusService:*');
        $this->workOnce();

        $request = ConsensusRequest::find($request->id);
        $this->assertSame('failed', $request->status, 'the first recovery ends the request; it does not wait for the bound');
        $this->assertNotNull($request->completed_at);
        $this->assertSame(1, (int) $request->finish_attempts, 'one recovery was enough');
        $this->assertNull($request->finish_holder, 'the lease is released with the terminal write');
        $report = app(TaskResumeText::class)->consensusRequestNotAnswered();
        $this->assertCount(1, Message::where('conversation_id', $conversation->id)->where('content', $report)->get(), 'the report is posted once');
        $this->assertSame(1, count(array_keys($this->telegram->textsFor($conversation->id), $report, true)), 'and delivered once');
        $this->assertSame('ended', TaskBudget::where('scope', TaskBudget::SCOPE_CONSENSUS)->firstOrFail()->state->value, 'the request\'s task ended with it');
        $this->assertSame(0, Delegation::count(), 'the recovery asked no contributor');
        $this->assertSame(0, $this->judgeRequests());

        $this->moveClock(3600);
        $this->runSweep();
        $this->assertSame(0, $this->queuedResumeJobs(), 'nothing is dispatched for it afterwards');
    }

    #[Test]
    public function r1f_a_process_that_dies_before_naming_its_batch_is_recovered_within_the_window(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $this->scriptJudge();
        // Dead after creating the request and before naming its batch; the contributors had finished.
        $request = $this->requestOfADeadProcess($conversation);
        $this->assertNull($request->batch_id, 'precondition: the batch was never named');
        $before = $this->workDone();

        // The lease it held has lapsed, long before a request without one would be looked at again.
        $join = (int) config('llm-client.delegation.max_seconds', 120) + \ClarionApp\LlmClient\Services\DelegationService::JOIN_WAIT_GRACE_SECONDS;
        $window = (int) config('llm-client.resume.detection_window_seconds', 300);
        $this->moveClock($this->leaseSeconds() + 30);
        $this->assertLessThan($join + $window, $this->leaseSeconds() + 30, 'precondition: well before the old rule would look');

        $out = $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), "the sweep hands the request to one job (sweep said: {$out})");
        $this->workOnce();

        $this->assertAnsweredOnce($conversation, $request, $before);
        $this->assertSame(1, $this->judgeRequests());
    }

    #[Test]
    public function the_contributor_path_mints_through_the_same_claim(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $request = $this->requestWithAStalledContributor($conversation);

        $out = $this->runSweep(pastAllLeases: true);
        $this->assertSame(1, $this->queuedResumeJobs(), "the interrupted contributor leads to one job (sweep said: {$out})");
        $this->assertSame(1, (int) ConsensusRequest::find($request->id)->finish_attempts, 'the recovery was minted through the request\'s own claim and counted');

        // Another pass over the same request, at once, hands it over no further.
        $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), 'one job only');
        $this->assertSame(1, (int) ConsensusRequest::find($request->id)->finish_attempts, 'and no second attempt');
    }

    // -----------------------------------------------------------------
    // Guards on the lease's own safety (green only once the lease exists;
    // each is shown red under its mutation)
    // -----------------------------------------------------------------

    #[Test]
    public function a_live_lease_is_never_handed_over(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $request = $this->requestWithAStalledContributor($conversation);
        $stalledRun = DB::table('agent_runs')->where('end_state', 'in_progress')->whereNotNull('conversation_id')
            ->whereIn('conversation_id', Delegation::pluck('helper_conversation_id'))->value('id');
        $this->assertNotNull($stalledRun, 'precondition: a contributor run is waiting to be found');

        // A finisher that is alive: its lease reaches past everything the sweep will look at.
        DB::table('consensus_requests')->where('id', $request->id)->update([
            'finish_holder' => (string) Str::uuid(),
            'finish_lease_expires_at' => now()->addSeconds(7200)->format('Y-m-d H:i:s.u'),
            'finish_attempts' => 0,
        ]);

        $out = $this->runSweep(pastAllLeases: true);
        $this->assertSame(0, $this->queuedResumeJobs(), "a request whose finisher is alive is left alone (sweep said: {$out})");
        $this->assertSame(0, (int) ConsensusRequest::find($request->id)->finish_attempts);
        $this->assertNull(app(ConsensusService::class)->requestOfContributorRun((string) $stalledRun), 'and its contributors do not lead to it');
    }

    #[Test]
    public function r1g_a_superseded_finisher_posts_nothing(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $this->shortLease();
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $winner = null;
        $this->serveJudge(function (int $call) use (&$winner, $conversation) {
            if ($call === 1) {
                $this->takeOverFromInsideTheJudgeCall();
                $winner = $this->terminalFields(ConsensusRequest::firstOrFail(), ['status', 'completed_at', 'answer_message_id', 'failure_reason', 'reconciled_answer']);
            }

            return $this->validJudgment();
        });

        $this->postRequestInAliveProcess($conversation);

        $this->assertNotNull($winner, 'the recovery finished the request while the first finisher was in its judge call');
        $this->assertSame('completed', $winner['status']);
        $request = ConsensusRequest::firstOrFail();
        $this->assertSame(1, (int) $request->finish_attempts, 'the recovery was minted');
        $this->assertSame($winner, $this->terminalFields($request, ['status', 'completed_at', 'answer_message_id', 'failure_reason', 'reconciled_answer']), 'the winner\'s terminal fields are unchanged');
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count(), 'one answer');
        $this->assertSame(1, count(array_keys($this->telegram->textsFor($conversation->id), self::ANSWER, true)), 'one delivery');
        $this->assertSame('completed', TaskBudget::where('scope', TaskBudget::SCOPE_CONSENSUS)->firstOrFail()->state->value);
        $this->assertSame(1, DB::table('task_budget_events')->where('task_budget_id', TaskBudget::where('scope', TaskBudget::SCOPE_CONSENSUS)->value('id'))->where('kind', 'ended')->count(), 'the task ended once');
    }

    #[Test]
    public function r1g_a_superseded_finisher_on_the_unreconciled_branch_writes_nothing(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $this->shortLease();
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $winner = null;
        $this->serveJudge(function (int $call) use (&$winner) {
            if ($call === 1) {
                $this->takeOverFromInsideTheJudgeCall();
                $winner = $this->terminalFields(ConsensusRequest::firstOrFail(), ['status', 'completed_at', 'answer_message_id', 'failure_reason']);

                return 'the judge could not make sense of this';
            }

            return $this->validJudgment();
        });

        $this->postRequestInAliveProcess($conversation);

        $this->assertNotNull($winner);
        $this->assertSame('completed', $winner['status'], 'the recovery answered');
        $request = ConsensusRequest::firstOrFail();
        $this->assertSame($winner, $this->terminalFields($request, ['status', 'completed_at', 'answer_message_id', 'failure_reason']), 'the first finisher\'s "unreconciled" changed nothing');
        $this->assertNull($request->failure_reason);
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count());
    }

    #[Test]
    public function r1g_a_superseded_finisher_on_the_exception_path_writes_nothing(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $this->shortLease();
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $winner = null;
        $this->serveJudge(function (int $call) use (&$winner) {
            if ($call === 1) {
                $this->takeOverFromInsideTheJudgeCall();
                $winner = $this->terminalFields(ConsensusRequest::firstOrFail(), ['status', 'completed_at', 'answer_message_id', 'failure_reason']);
            }

            return $this->validJudgment();
        });
        // After the judge answers, the first finisher's own work fails: the cost of the batch cannot be read
        // (the winner's read, which comes first, succeeds).
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            if (str_contains($query->sql, 'SUM(total_cost)') && ++$reads === 2) {
                throw new \RuntimeException('the cost of the batch could not be read');
            }
        });

        $this->postRequestInAliveProcess($conversation);

        $this->assertNotNull($winner);
        $this->assertSame('completed', $winner['status'], 'the recovery answered');
        $request = ConsensusRequest::firstOrFail();
        $this->assertSame($winner, $this->terminalFields($request, ['status', 'completed_at', 'answer_message_id', 'failure_reason']), 'the first finisher\'s exception overwrote nothing');
        $this->assertNull($request->failure_reason);
    }

    #[Test]
    public function r1h_a_live_slow_judge_is_not_taken_over(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $this->shortLease();
        config(['llm-client.eval_judging.timeout_ms' => 20000]);
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $jobsSeen = 0;
        $this->serveJudge(function (int $call) use (&$jobsSeen) {
            $this->useRealQueue();
            // The judge takes 18 s; the sweep runs every 6 s meanwhile.
            for ($step = 0; $step < 3; $step++) {
                $this->moveClock(6);
                $this->runSweep();
                $jobsSeen += $this->queuedResumeJobs();
            }

            return $this->validJudgment();
        });

        $this->postRequestInAliveProcess($conversation);

        $request = ConsensusRequest::firstOrFail();
        $this->assertSame(0, $jobsSeen, 'no recovery was queued while the judge was working');
        $this->assertSame(0, (int) $request->finish_attempts, 'no recovery was minted');
        $this->assertSame('completed', $request->status);
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count(), 'one answer, posted by the original finisher');
        $this->assertSame(1, $this->judgeCalls, 'one judge call');
    }

    #[Test]
    public function r1i_a_long_join_wait_keeps_the_lease(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $this->shortLease();
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $this->scriptJudge();
        $jobsSeen = 0;
        $reaches = 0;
        $jobs = [];
        $this->injectFaults(function (string $point) use (&$jobsSeen, &$reaches, &$jobs) {
            if ($point !== 'during_join_wait') {
                return;
            }
            $reaches++;
            if ($reaches === 1) {
                $jobs = array_map(fn (string $key) => $this->memberJobsFor($this->delegationOf($key)->id)[0], ['a', 'b', 'c']);
                $this->workMember($jobs[0]);
                $this->workMember($jobs[1]);
                $this->useRealQueue();

                return;
            }
            // Contributor c finishes only after three leases' worth of time.
            $this->moveClock(4);
            $this->runSweep();
            $jobsSeen += $this->queuedResumeJobs();
            if ($reaches === 9) {
                $this->workMember($jobs[2]);
            }
        });

        $this->postRequestInAliveProcess($conversation);

        $request = ConsensusRequest::firstOrFail();
        $this->assertGreaterThan(3 * $this->leaseSeconds(), (int) Carbon::parse('2026-10-12 09:00:00')->diffInSeconds(now()), 'precondition: the wait outlasted three leases');
        $this->assertSame(0, $jobsSeen, 'no recovery was queued during the wait');
        $this->assertSame(0, (int) $request->finish_attempts);
        $this->assertSame('completed', $request->status);
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count());
    }

    #[Test]
    public function r1j_a_lost_renew_writes_nothing(): void
    {
        $this->scenario = 'consensus_finish_recovery';
        $this->shortLease();
        $conversation = $this->rootConversation('sync', $this->coordinator);
        $this->serveJudge(fn () => $this->validJudgment());
        $request = $this->requestOfADeadProcess($conversation, work: ['a', 'b']);
        $this->shapeAsFinishedByADeadHolder($request);
        $this->useRealQueue();

        // The first recovery is in its join wait (contributor c has not run) when its lease lapses and the sweep takes over.
        $reaches = 0;
        $this->injectFaults(function (string $point) use (&$reaches) {
            if ($point === 'during_join_wait' && ++$reaches === 1) {
                $this->moveClock($this->leaseSeconds() + 1);
                $this->runSweep();
            }
        });
        $this->moveClock(1);
        $this->runSweep();
        $this->assertSame(1, $this->queuedResumeJobs(), 'precondition: the first recovery is queued');
        $this->workOnce();

        $this->assertSame(0, $this->judgeCalls, 'the first recovery lost its lease and made no judge call');
        $this->assertSame(0, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count(), 'and wrote no answer');
        $this->assertSame(1, $this->queuedResumeJobs(), 'the second recovery is queued');
        $this->workOnce();

        $this->assertSame(1, $this->judgeCalls, 'judge calls in all: one');
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count(), 'the second recovery answered once');
        $this->assertSame(2, (int) ConsensusRequest::find($request->id)->finish_attempts);
    }

    // -----------------------------------------------------------------
    // Building requests
    // -----------------------------------------------------------------

    private function scriptJudge(): void
    {
        $this->script()->finalAnswer(json_encode(['classification' => 'agreed', 'reconciled_answer' => self::ANSWER, 'positions' => []]));
    }

    private function validJudgment(): string
    {
        return json_encode(['classification' => 'agreed', 'reconciled_answer' => self::ANSWER, 'positions' => []]);
    }

    private function postRequest(Conversation $conversation): void
    {
        $this->actingAs($this->fixture()->user, 'api')->postJson('/api/clarion-app/llm-client/consensus-requests', [
            'conversation_id' => $conversation->id,
            'question' => self::QUESTION,
        ]);
    }

    /**
     * The request's process dies at its first wait, after $work contributors
     * have finished: the tables are put back as the death left them.
     *
     * @param list<string> $work
     */
    private function requestOfADeadProcess(Conversation $conversation, array $work = ['a', 'b', 'c']): ConsensusRequest
    {
        Queue::fake([ResumeInterruptedRunJob::class, RunDelegationBatchMemberJob::class]);
        $tree = null;
        $reached = 0;
        $this->injectFaults(function (string $point) use (&$tree, &$reached, $work) {
            if ($point !== 'during_join_wait' || ++$reached > 1) {
                return;
            }
            foreach ($work as $key) {
                $this->workMember($this->memberJobsFor($this->delegationOf($key)->id)[0]);
            }
            $tree = $this->snapshotTree();
            throw new InjectedFault('the request process died');
        });

        $this->ledger->expect('the request process died');
        try {
            $this->postRequest($conversation);
        } catch (\Throwable) {
            // The request's response is gone with its process.
        }
        $this->assertNotNull($tree, 'the request reached its wait');
        $this->restoreTree($tree);
        $this->app->instance(FaultInjector::class, new class implements FaultInjector {
            public function reach(string $point): void
            {
            }
        });

        $request = ConsensusRequest::firstOrFail();
        $this->assertSame('in_progress', $request->status, 'precondition: the request never finished');
        $this->assertNull($request->answer_message_id);
        $this->assertSame(0, $this->judgeRequests(), 'precondition: nothing was reconciled');

        return $request;
    }

    /**
     * The request's process dies after creating the request and before
     * writing its first contributor's row. No fault point precedes that row,
     * so the death is taken at the point right after it and the tables are
     * shaped: put back as they were then, without that one delegation row
     * and the helper conversation it named.
     */
    private function requestOfAProcessDeadBeforeAnyContributor(Conversation $conversation): ConsensusRequest
    {
        Queue::fake([ResumeInterruptedRunJob::class, RunDelegationBatchMemberJob::class]);
        $tree = null;
        $this->injectFaults(function (string $point) use (&$tree) {
            if ($point !== 'after_delegation_row' || $tree !== null) {
                return;
            }
            $tree = $this->snapshotTree();
            throw new InjectedFault('the request process died');
        });

        $this->ledger->expect('the request process died');
        try {
            $this->postRequest($conversation);
        } catch (\Throwable) {
            // The request's response is gone with its process.
        }
        $this->assertNotNull($tree, 'the request reached its first contributor');
        $helperConversations = array_map(fn (array $row) => $row['helper_conversation_id'], $tree['agent_delegations']);
        $tree['agent_delegations'] = [];
        $tree['conversations'] = array_values(array_filter($tree['conversations'], fn (array $row) => !in_array($row['id'], $helperConversations, true)));
        $this->restoreTree($tree);
        $this->app->instance(FaultInjector::class, new class implements FaultInjector {
            public function reach(string $point): void
            {
            }
        });

        $request = ConsensusRequest::firstOrFail();
        $this->assertSame('in_progress', $request->status, 'precondition: the request never finished');
        $this->assertNotNull($request->finish_holder, 'precondition: the request was born held');
        $this->assertSame(0, Delegation::count(), 'precondition: no contributor was asked');
        $this->assertSame('running', TaskBudget::where('scope', TaskBudget::SCOPE_CONSENSUS)->firstOrFail()->state->value, 'precondition: the request\'s task is open');

        return $request;
    }

    /** One contributor finished, one stalled mid-contribution, one never started; the request's process gone. */
    private function requestWithAStalledContributor(Conversation $conversation): ConsensusRequest
    {
        $this->scriptJudge();
        Queue::fake([ResumeInterruptedRunJob::class, RunDelegationBatchMemberJob::class]);
        $tree = null;
        $this->atEachJoinPoll(function (int $poll) use (&$tree) {
            $job = fn (string $key) => $this->memberJobsFor($this->delegationOf($key)->id)[0];
            if ($poll === 1) {
                $this->killTreeAt(fn () => $this->workMember($job('b')), 'after_tool_recorded', 1);
                $this->workMember($job('a'));
            } elseif ($poll === 2) {
                $tree = $this->snapshotTree();
                throw new InjectedFault('the request process died');
            }
        });
        $this->ledger->expect('the request process died');
        try {
            $this->postRequest($conversation);
        } catch (\Throwable) {
            // gone with its process
        }
        $this->assertNotNull($tree, 'the request reached its wait');
        $this->restoreTree($tree);

        $request = ConsensusRequest::firstOrFail();
        $this->assertSame('in_progress', $request->status, 'precondition');
        $this->assertSame(['completed', 'in_progress', 'queued'], [$this->delegationOf('a')->status, $this->delegationOf('b')->status, $this->delegationOf('c')->status], 'precondition: finished, stalled, never started');

        return $request;
    }

    /**
     * The request, its batch named, held by a finisher that is gone and whose
     * lease has lapsed. The holder is the one the dead process itself left
     * (the request is born held); only the batch name and the lapse are
     * shaped.
     */
    private function shapeAsFinishedByADeadHolder(ConsensusRequest $request): void
    {
        DB::table('consensus_requests')->where('id', $request->id)->update([
            'batch_id' => Delegation::whereNotNull('batch_id')->value('batch_id'),
            'finish_lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.u'),
            'finish_attempts' => 0,
        ]);
    }

    /** The original process, alive, runs the request to its end (every contributor finishes at its first wait). */
    private function postRequestInAliveProcess(Conversation $conversation): void
    {
        Queue::fake([ResumeInterruptedRunJob::class, RunDelegationBatchMemberJob::class]);
        if ($this->customInjector === null) {
            $reached = 0;
            $this->injectFaults(function (string $point) use (&$reached) {
                if ($point === 'during_join_wait' && ++$reached === 1) {
                    foreach (['a', 'b', 'c'] as $key) {
                        $this->workMember($this->memberJobsFor($this->delegationOf($key)->id)[0]);
                    }
                }
            });
        }
        $this->postRequest($conversation);
    }

    private ?\Closure $customInjector = null;

    /** The fault seam, for the next request process, calling $at on every point it reaches. */
    /** The request's terminal fields as comparable values (a timestamp compares by its text, not by object identity). */
    private function terminalFields(ConsensusRequest $request, array $fields): array
    {
        return array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s.u') : $value, $request->only($fields));
    }

    private function injectFaults(\Closure $at): void
    {
        $this->customInjector = $at;
        $this->app->instance(FaultInjector::class, new class($at) implements FaultInjector {
            public function __construct(private \Closure $at)
            {
            }

            public function reach(string $point): void
            {
                ($this->at)($point);
            }
        });
    }

    /** The original finisher's judge call outlasts its lease; the sweep and a worker take the request over and finish it. */
    private function takeOverFromInsideTheJudgeCall(): void
    {
        $this->useRealQueue();
        $judgeBound = (int) ceil((int) config('llm-client.eval_judging.timeout_ms', 20000) / 1000);
        $this->moveClock(max($this->leaseSeconds(), $judgeBound + 10) + 1);
        $this->runSweep();
        $this->workOnce();
    }

    /** The reconciliation judge's replies: $reply(callNumber) returns the reply text (call 1 is the first finisher's). */
    private function serveJudge(\Closure $reply): void
    {
        $this->script()->addRule(new LaneRule(
            lane: RequestLane::AgentTurn,
            predicate: fn (CapturedPayload $payload) => str_starts_with((string) ($payload->messages[0]['content'] ?? ''), self::JUDGE_OPENING),
            respond: function (CapturedPayload $payload) use ($reply) {
                $call = ++$this->judgeCalls;

                return (new ResponseScript())->finalAnswer($reply($call))->steps[0];
            },
            label: 'judge',
        ));
    }

    /** A short lease, so the journeys that outlast it stay short. */
    private function shortLease(): void
    {
        config([
            'llm-client.resume.detection_window_seconds' => 10,
            'llm-client.resume.consensus_finish_lease_seconds' => 10,
        ]);
    }

    private function leaseSeconds(): int
    {
        return (int) config('llm-client.resume.consensus_finish_lease_seconds', 300);
    }

    // -----------------------------------------------------------------
    // Driving the real sweep and a real worker
    // -----------------------------------------------------------------

    private function moveClock(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    private function useRealQueue(): void
    {
        if ($this->realQueue) {
            return;
        }
        $this->realQueue = true;
        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        // Whatever the journey faked so far, the sweep and the worker now talk to a real queue.
        Queue::clearResolvedInstance('queue');
        foreach (['queue', 'queue.worker', 'queue.failer'] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        config([
            'queue.connections.database' => ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false],
            'queue.failed' => ['driver' => 'null'],
        ]);
    }

    /** The sweep command, its jobs going to the database queue. Returns what it printed. */
    private function runSweep(bool $pastAllLeases = false): string
    {
        $this->useRealQueue();
        if ($pastAllLeases) {
            $this->travelPastAllLeases();
        }
        config(['queue.default' => 'database']);
        try {
            $this->assertSame(0, Artisan::call('llm-client:resume-interrupted-runs'), 'the sweep ran');

            return trim(Artisan::output());
        } finally {
            config(['queue.default' => 'sync']);
        }
    }

    /** One real worker takes one job off the resume queue (work the job starts runs inline). */
    private function workOnce(): void
    {
        $this->useRealQueue();
        config(['queue.default' => 'sync']);
        $this->app->forgetScopedInstances();
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1, '--queue' => (string) config('llm-client.resume.queue', 'default')]);
    }

    private function queuedResumeJobs(): int
    {
        return Schema::hasTable('jobs')
            ? DB::table('jobs')->where('payload', 'like', '%'.class_basename(ResumeConsensusRequestJob::class).'%')->count()
            : 0;
    }

    // -----------------------------------------------------------------
    // Reading what happened
    // -----------------------------------------------------------------

    private function judgeRequests(): int
    {
        return collect($this->transport()->capturedPayloadsForLane(RequestLane::AgentTurn))
            ->filter(fn ($payload) => str_starts_with((string) ($payload->messages[0]['content'] ?? ''), self::JUDGE_OPENING))
            ->count();
    }

    private function delegationOf(string $key): Delegation
    {
        return Delegation::where('helper_agent_id', $this->contributors[$key]->id)->firstOrFail();
    }

    /** @return array{delegations: int, runs: int, notes: int} what the contributors have done so far */
    private function workDone(): array
    {
        return [
            'delegations' => Delegation::count(),
            'runs' => DB::table('agent_runs')->where('kind', 'interactive')->count(),
            'notes' => count($this->noteWrites),
        ];
    }

    private function assertAnsweredOnce(Conversation $conversation, ConsensusRequest $request, array $workBefore): void
    {
        $request = ConsensusRequest::find($request->id);
        $this->assertSame('completed', $request->status, 'the request ended');
        $this->assertNotNull($request->completed_at);
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('role', 'assistant')->where('content', self::ANSWER)->count(), 'exactly one answer message');
        $this->assertSame($request->answer_message_id, Message::where('conversation_id', $conversation->id)->where('content', self::ANSWER)->value('id'));
        $this->assertSame(1, count(array_keys($this->telegram->textsFor($conversation->id), self::ANSWER, true)), 'delivered once');
        $this->assertSame('completed', TaskBudget::where('scope', TaskBudget::SCOPE_CONSENSUS)->firstOrFail()->state->value, 'the request\'s task ended with it');
        $this->assertSame($workBefore, $this->workDone(), 'no contributor ran again');
    }
}
