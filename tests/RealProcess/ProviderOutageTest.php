<?php

namespace Tests\RealProcess;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LiveClient;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S6a, S6b and S6c: the model provider goes away part-way through a streamed
 * task and comes back after an outage of a given length. The provider retry
 * ladder is the production one (10, 30, 90, 180 s), never compressed.
 */
#[Group('real-process')]
class ProviderOutageTest extends RealProcessTestCase
{
    use ReadsLiveState;

    private const GREETING = 'Hello again, the live installation is answering.';

    /**
     * Five steps: three writes to the ledger, each paired with a call that is
     * not `execute_operation`, then the closing reply. A rule keyed on the
     * greeting answers a message sent after the outage.
     */
    private function fiveStepScenario(): LiveScenario
    {
        return LiveScenario::new()
            ->rule(['user_contains' => 'Say hello'], ['content' => self::GREETING])
            ->rule(['assistant_tool_turns' => 0], ['tool_calls' => [LiveScenario::ledgerWrite('c1', 1), LiveScenario::listApplications('a0')], 'chunk_delay_ms' => 100])
            ->rule(['assistant_tool_turns' => 1], ['tool_calls' => [LiveScenario::ledgerWrite('c2', 2), LiveScenario::listApplications('a1')], 'chunk_delay_ms' => 100])
            ->rule(['assistant_tool_turns' => 2], ['tool_calls' => [LiveScenario::listApplications('a2')], 'chunk_delay_ms' => 100])
            ->rule(['assistant_tool_turns' => 3], ['tool_calls' => [LiveScenario::ledgerWrite('c3', 3), LiveScenario::listApplications('a3')], 'chunk_delay_ms' => 100])
            ->helperAnswersAtOnce()
            ->otherwise('The live task is complete.');
    }

    /** Start the task, wait for step 2's tool result, then take the model away for $seconds. */
    private function startAndCutModel(int $seconds): array
    {
        $this->assertReady();
        $this->model->setScenario($this->fiveStepScenario());
        $this->live->start('web', 'worker:http', 'worker:default', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);

        $this->assertSame(201, $client->startTask($conversation->id, 'Do the live task.')->getStatusCode());
        $run = $this->waitForRun($conversation->id);

        $this->live->waitForLedger('done', 'c2', 60);
        $this->model->stopFor($seconds);
        $downAt = microtime(true);

        return [$client, $conversation, $run, $downAt];
    }

    /** @return list<object> the messages the user could read that the task added between two moments */
    private function visibleBetween(string $conversationId, float $from, float $to): array
    {
        return array_values(array_filter($this->messagesOf($conversationId), function ($m) use ($from, $to) {
            $at = $this->unix($m->created_at);
            // Messages carry whole seconds.
            return $at >= floor($from) && $at <= $to && $m->role === 'assistant' && trim((string) $m->content) !== '';
        }));
    }

    private function waitUntilRunEnds(string $runId, float $seconds): object
    {
        $this->live->waitUntil(fn () => DB::table('agent_runs')->where('id', $runId)->value('end_state') !== 'in_progress', $seconds, 'the run ends', 1.0);

        return DB::table('agent_runs')->where('id', $runId)->first();
    }

    private function retryEvents(string $runId, string $kind): int
    {
        return DB::table('agent_run_resume_events')->where('run_id', $runId)->where('kind', $kind)->count();
    }

    private function assertNoWriteRepeated(): array
    {
        $calls = $this->ledgerByCall();
        foreach ($calls as $call => $count) {
            $this->assertLessThanOrEqual(1, $count['started'], "{$call} started at most once");
            $this->assertLessThanOrEqual(1, $count['done'], "{$call} done at most once");
        }

        return $calls;
    }

    #[Test]
    public function ninety_second_outage_is_outlasted(): void
    {
        $this->situation('S6a', ['C134-3']);
        [, $conversation, $run, $downAt] = $this->startAndCutModel(90);

        $row = $this->waitUntilRunEnds($run->id, 240);
        $endedAt = microtime(true);
        $this->assertSame('completed', $row->end_state, 'the task completed: ' . ($row->end_reason ?? ''));

        $outage = $this->model->outages()[0];
        $scheduled = $this->retryEvents($run->id, 'provider_retry_scheduled');
        $this->recorder->observe('attempts', $scheduled + 1);
        $this->recorder->observe('failed_attempts', $scheduled);
        $this->recorder->observe('ended_by', 'service_returned');
        $this->recorder->observe('outage_seconds', round(($outage['up_at'] ?? $downAt) - $downAt, 1));
        $this->recorder->observe('completed_after_s', round($endedAt - $downAt, 1));
        $this->assertGreaterThanOrEqual(1, $scheduled, 'the outage cost at least one retry');
        $this->assertSame(0, $this->retryEvents($run->id, 'provider_retry_exhausted'), 'the ladder was not exhausted');
        $this->assertCount(0, $this->notices($conversation->id, 'provider_unavailable'), 'no "provider unavailable" report');

        // The only text the user was shown while the provider was away is the waiting notice.
        $upAt = $outage['up_at'] ?? ($downAt + 90);
        $during = $this->visibleBetween($conversation->id, $downAt, $upAt);
        foreach ($during as $message) {
            $this->assertTrue($this->isNotice($message), 'only notices were added during the outage, saw: ' . substr((string) $message->content, 0, 80));
            $this->assertSame('provider_waiting', json_decode((string) $message->tool_data, true)['notice'] ?? null);
        }
        $this->recorder->observe('waiting_notices', count($this->notices($conversation->id, 'provider_waiting')));

        $calls = $this->assertNoWriteRepeated();
        foreach (['c1', 'c2', 'c3'] as $call) {
            $this->assertSame(['started' => 1, 'done' => 1], $calls[$call], "{$call} ran exactly once");
        }
        $replies = $this->agentReplies($conversation->id);
        $this->assertSame('The live task is complete.', end($replies)->content);
        $this->assertCount(5, $replies, 'one reply per step');
    }

    #[Test]
    public function fifteen_minute_outage_reports_unavailable(): void
    {
        $this->situation('S6b', ['C134-3']);
        [$client, $conversation, $run, $downAt] = $this->startAndCutModel(900);

        $row = $this->waitUntilRunEnds($run->id, 600);
        $failedAfter = microtime(true) - $downAt;
        $this->assertSame('failed', $row->end_state, 'the run failed');
        $this->recorder->observe('ended_by', 'ladder');
        $this->recorder->observe('failed_after_s', round($failedAfter, 1));
        $this->assertSame(1, $this->retryEvents($run->id, 'provider_retry_exhausted'), 'the ladder was exhausted once');
        $scheduled = $this->retryEvents($run->id, 'provider_retry_scheduled');
        $this->recorder->observe('attempts', $scheduled + 1);
        $this->assertSame(4, $scheduled, 'four waits, so five attempts');

        // The report: once, naming the steps that completed.
        $this->live->waitUntil(fn () => count($this->notices($conversation->id, 'provider_unavailable')) >= 1, 30, 'the report is posted');
        $reports = $this->notices($conversation->id, 'provider_unavailable');
        $this->assertCount(1, $reports, 'the "provider unavailable" report was posted once');
        $completed = (int) DB::table('agent_run_steps')->where('run_id', $run->id)->where('end_state', 'completed')->count();
        $this->assertGreaterThanOrEqual(2, $completed);
        $this->assertStringContainsString("{$completed} steps were completed and are kept.", $reports[0]->content);
        $this->assertSame(0, (int) DB::table('conversations')->where('id', $conversation->id)->value('is_processing'), 'the conversation was released');

        // No raw transport text and no secret in anything the task wrote.
        foreach ($this->messagesOf($conversation->id) as $message) {
            $text = json_encode($message);
            $this->assertDoesNotMatchRegularExpression('/cURL|Connection refused|Failed to connect|127\.0\.0\.1/i', $text, 'no raw transport text in a message');
            foreach ($this->canaries() as $kind => $canary) {
                $this->assertStringNotContainsString($canary, $text, "no {$kind} canary in a message");
            }
        }

        $calls = $this->assertNoWriteRepeated();
        $this->assertSame(['started' => 1, 'done' => 1], $calls['c2']);
        $this->assertArrayNotHasKey('c3', $calls, 'the task did not get past the outage');

        // The report is not repeated while the outage lasts.
        $this->live->waitUntil(fn () => $this->model->outages()[0]['up_at'] !== null, 900, 'the stand-in is back', 1.0);
        $upAt = $this->model->outages()[0]['up_at'];
        $this->recorder->observe('outage_seconds', round($upAt - $downAt, 1));
        $this->assertCount(1, $this->notices($conversation->id, 'provider_unavailable'));

        // After the provider is back, a new message gets a reply.
        usleep(2_000_000);
        $this->assertSame(201, $client->startTask($conversation->id, 'Say hello.')->getStatusCode());
        $this->live->waitUntil(function () use ($conversation) {
            foreach ($this->agentReplies($conversation->id) as $reply) {
                if ($reply->content === self::GREETING) {
                    return true;
                }
            }

            return false;
        }, 90, 'a reply to the new message');
        $this->assertCount(1, $this->notices($conversation->id, 'provider_unavailable'), 'still one report');
        $this->assertNoWriteRepeated();
    }

    #[Test]
    public function service_returns_before_the_final_retry(): void
    {
        $this->situation('S6c', ['C134-3']);
        // The attempts fall at about 0, 10, 40, 130 and 310 s after the first failure.
        [, $conversation, $run, $downAt] = $this->startAndCutModel(240);

        $row = $this->waitUntilRunEnds($run->id, 420);
        $endedAt = microtime(true);
        $this->assertSame('completed', $row->end_state, 'the task completed: ' . ($row->end_reason ?? ''));

        $outage = $this->model->outages()[0];
        $scheduled = $this->retryEvents($run->id, 'provider_retry_scheduled');
        $this->recorder->observe('attempts', $scheduled + 1);
        $this->recorder->observe('ended_by', 'service_returned');
        $this->recorder->observe('outage_seconds', round(($outage['up_at'] ?? $downAt) - $downAt, 1));
        $this->recorder->observe('completed_after_s', round($endedAt - $downAt, 1));
        $this->assertSame(4, $scheduled, 'four attempts failed');
        $this->assertSame(0, $this->retryEvents($run->id, 'provider_retry_exhausted'), 'the ladder was not exhausted');
        $this->assertGreaterThan($downAt + 240, $endedAt, 'the task needed the 5th attempt');
        $this->assertCount(0, $this->notices($conversation->id, 'provider_unavailable'), 'no "provider unavailable" report');

        $calls = $this->assertNoWriteRepeated();
        foreach (['c1', 'c2', 'c3'] as $call) {
            $this->assertSame(['started' => 1, 'done' => 1], $calls[$call], "{$call} ran exactly once");
        }
        $replies = $this->agentReplies($conversation->id);
        $this->assertSame('The live task is complete.', end($replies)->content);
    }
}
