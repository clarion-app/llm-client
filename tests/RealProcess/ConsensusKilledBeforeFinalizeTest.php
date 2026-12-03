<?php

namespace Tests\RealProcess;

use ClarionApp\LlmClient\Models\RoleAssignment;
use ClarionApp\LlmClient\Services\RoleAssignmentService;
use ClarionApp\LlmClient\ValueObjects\ModelRole;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S11: the process that finishes a multi-opinion request dies inside the
 * judge call. The request must still end, once, with its own answer.
 */
#[Group('real-process')]
class ConsensusKilledBeforeFinalizeTest extends RealProcessTestCase
{
    use ReadsLiveState;

    private const WINDOW = 10;
    private const CADENCE = 5;
    private const JUDGE_BOUND = 20;
    private const DEFAULT_WORKERS = ['worker:default', 'worker:default#2'];
    private const ANSWER = 'The contributors agree: the live answer.';

    private function scenario(int $judgeDelayMs): LiveScenario
    {
        $judge = json_encode(['classification' => 'agreed', 'reconciled_answer' => self::ANSWER, 'positions' => []]);

        return LiveScenario::new()
            ->rule(['judge' => true], ['content' => $judge, 'delay_ms' => $judgeDelayMs], 'judge')
            ->helperAnswersAtOnce()
            ->otherwise('The live task is complete.');
    }

    /** The judge's role is installation-wide in the live installation (the fixtures assign only the inference role). */
    private function assignJudge(): void
    {
        app(RoleAssignmentService::class)->set(ModelRole::Judge, RoleAssignment::INSTALLATION_SCOPE_ID, $this->serverId, 'live-model');
    }

    private function judgeRequests(): int
    {
        return count(array_filter($this->model->requests(), fn ($r) => ($r['matched_rule'] ?? '') === 'judge'));
    }

    /** @return resource the open request */
    private function startRequest(string $conversationId)
    {
        $this->assignJudge();
        // Two workers on the default queue: the backend's own five-second job runs there every few seconds, and a
        // recovery job that waited behind it for longer than the (shortened) lease would be superseded by the next
        // mint and counted as an interruption that never happened.
        $this->live->start('web', ...self::DEFAULT_WORKERS, ...['worker:delegation-batches', 'cron']);

        return $this->clientFor(0)->consensusDetached('Which colour is best, and why?', $conversationId);
    }

    private function requestRow(string $conversationId): ?object
    {
        return DB::table('consensus_requests')->where('conversation_id', $conversationId)->first() ?: null;
    }

    private function waitForJudgeCall(int $beyond, float $seconds): float
    {
        $this->live->waitUntil(fn () => $this->judgeRequests() > $beyond, $seconds, 'a judge call arrives at the model', 0.02);

        return microtime(true);
    }

    private function assertOneAnswer(string $conversationId, object $request, string $text): void
    {
        $answers = $this->agentReplies($conversationId);
        $this->assertCount(1, $answers, 'exactly one answer message: ' . json_encode(array_map(fn ($m) => substr((string) $m->content, 0, 50), $answers)));
        $this->assertSame($text, $answers[0]->content);
        if ($request->answer_message_id !== null) {
            $this->assertSame($request->answer_message_id, $answers[0]->id);
        }
    }

    private function assertContributorsRanOnce(object $request): void
    {
        $members = DB::table('agent_delegations')->where('batch_id', $request->batch_id)->get();
        $this->assertCount(3, $members, 'three contributors');
        foreach ($members as $member) {
            // The contributor's own run is the interactive one that carries the batch-member driver;
            // a system-initiated run beside it is a side call of the same turn, not a second start.
            $runs = DB::table('agent_runs')->where('conversation_id', $member->helper_conversation_id)->where('kind', 'interactive')->get(['id', 'kind', 'started_at', 'end_state', 'resume_count', 'resume_driver']);
            $this->assertCount(1, $runs, 'a contributor was run once: ' . json_encode($runs));
            $this->assertSame('batch_member', $runs[0]->resume_driver);
            $this->assertSame(0, (int) $runs[0]->resume_count, 'no contributor was resumed');
        }
    }

    private function budgetState(): string
    {
        return (string) DB::table('task_budgets')->where('scope', 'consensus')->value('state');
    }

    #[Test]
    public function killed_before_finalize(): void
    {
        $this->situation('S11', ['G1', 'SC-003']);
        $this->assertReady();
        $this->model->setScenario($this->scenario(8000));
        $conversation = $this->makeConversation(0);
        $socket = $this->startRequest($conversation->id);

        $this->waitForJudgeCall(0, 90);
        $killedAt = microtime(true);
        $this->live->kill('web');
        fclose($socket);

        $request = null;
        $mintedAt = null;
        $this->live->waitUntil(function () use ($conversation, &$request, &$mintedAt, $killedAt) {
            $request = $this->requestRow($conversation->id);
            if ($mintedAt === null && $request !== null && (int) $request->finish_attempts >= 1) {
                $mintedAt = microtime(true) - $killedAt;
            }

            return $request !== null && $request->status !== 'in_progress';
        }, 120, 'the request ends', 0.25);
        $endedAfter = microtime(true) - $killedAt;

        $this->recorder->observe('recovery_minted_after_s', $mintedAt === null ? null : round($mintedAt, 1));
        $this->recorder->observe('ended_after_s', round($endedAfter, 1));
        $this->recorder->observe('finish_attempts', (int) $request->finish_attempts);
        $this->recorder->observe('judge_calls', $this->judgeRequests());

        $this->assertSame('completed', $request->status);
        // The recovery is minted once the judge-stretch lease (max(W, K + 10) = 30 s) has lapsed and a sweep has run.
        $lease = max(self::WINDOW, self::JUDGE_BOUND + 10);
        $this->assertNotNull($mintedAt, 'a recovery was minted');
        $this->assertLessThanOrEqual($lease + self::CADENCE + 3, $mintedAt, 'recovery within the judge-stretch lease plus one cadence');
        $this->assertGreaterThanOrEqual(1, (int) $request->finish_attempts);
        // The recovery then makes its own judge call (8 s) and writes the answer.
        $this->assertLessThanOrEqual($lease + self::CADENCE + 3 + 8 + 10, $endedAfter, 'the answer followed the recovery within a judge call and a pickup');

        $this->assertOneAnswer($conversation->id, $request, self::ANSWER);
        $this->assertContributorsRanOnce($request);
        $this->assertNotSame('running', $this->budgetState(), 'the request\'s task ended');
        $this->recorder->observe('task_state', $this->budgetState());
    }

    #[Test]
    public function killed_until_the_bound(): void
    {
        $this->situation('S11-bound', ['G1', 'SC-003']);
        $this->assertReady();
        $this->model->setScenario($this->scenario(8000));
        $conversation = $this->makeConversation(0);
        $socket = $this->startRequest($conversation->id);

        $this->waitForJudgeCall(0, 90);
        $this->live->kill('web');
        fclose($socket);

        // Each recovery is killed inside its own judge call, until the bound ends the request.
        $kills = 0;
        $request = null;
        $deadline = microtime(true) + 360;
        while (microtime(true) < $deadline) {
            $request = $this->requestRow($conversation->id);
            if ($request->status !== 'in_progress') {
                break;
            }
            if ($this->judgeRequests() > $kills + 1 - 1 + $kills && false) {
                break;
            }
            if ($this->judgeRequests() >= $kills + 2) {
                foreach (self::DEFAULT_WORKERS as $worker) {
                    $this->live->kill($worker);
                }
                $kills++;
                usleep(500_000);
                $this->live->start(...self::DEFAULT_WORKERS);
            }
            usleep(100_000);
        }
        $request = $this->requestRow($conversation->id);
        $this->recorder->observe('recovery_kills', $kills);
        $this->recorder->observe('finish_attempts', (int) $request->finish_attempts);
        $this->recorder->observe('judge_calls', $this->judgeRequests());

        $this->assertSame('failed', $request->status, 'the request ended failed');
        $this->assertSame((int) config('llm-client.resume.max_consecutive_interruptions', 3), $kills, 'every recovery up to the bound was killed');
        $this->assertStringContainsString('repeated interruptions', (string) $request->failure_reason);

        // The failed report: once, and no answer message.
        $this->live->waitUntil(fn () => count($this->agentReplies($conversation->id)) >= 1, 30, 'the report is delivered');
        sleep(self::CADENCE * 2);
        $reports = $this->agentReplies($conversation->id);
        $this->assertCount(1, $reports, 'the failed report was posted once: ' . json_encode(array_map(fn ($m) => substr((string) $m->content, 0, 60), $reports)));
        $this->assertNull($request->answer_message_id);
        $this->assertNotSame(self::ANSWER, $reports[0]->content);
        $this->assertContributorsRanOnce($request);
        $this->assertNotSame('running', $this->budgetState(), 'the request\'s task ended');
        $this->assertSame($kills + 1, $this->judgeRequests(), 'one judge call for the original and each killed recovery');
    }

    #[Test]
    public function a_live_slow_judge_is_not_taken_over(): void
    {
        $this->situation('S11-slow', ['G1', 'C2']);
        $this->assertReady();
        // Longer than the detection window (10 s), shorter than the judge's own 20 s bound.
        $this->model->setScenario($this->scenario(18000));
        $conversation = $this->makeConversation(0);
        $socket = $this->startRequest($conversation->id);

        $maxAttempts = 0;
        $resumeJobs = 0;
        $request = null;
        $deadline = microtime(true) + 120;
        while (microtime(true) < $deadline) {
            $request = $this->requestRow($conversation->id);
            if ($request !== null) {
                $maxAttempts = max($maxAttempts, (int) $request->finish_attempts);
                if ($request->status !== 'in_progress') {
                    break;
                }
            }
            $resumeJobs += DB::table('jobs')->where('payload', 'like', '%ResumeConsensusRequestJob%')->count();
            usleep(250_000);
        }
        fclose($socket);
        $this->recorder->observe('max_finish_attempts_seen', $maxAttempts);
        $this->recorder->observe('resume_job_rows_seen', $resumeJobs);
        $this->recorder->observe('judge_calls', $this->judgeRequests());

        $this->assertSame('completed', $request->status);
        $this->assertSame(0, $maxAttempts, 'finish_attempts stayed 0');
        $this->assertSame(0, $resumeJobs, 'no recovery job was ever queued');
        $this->assertSame(0, (int) $request->finish_attempts);
        $this->assertSame(1, $this->judgeRequests(), 'the judge was called once');
        $this->assertOneAnswer($conversation->id, $request, self::ANSWER);
        $this->assertContributorsRanOnce($request);
    }
}
