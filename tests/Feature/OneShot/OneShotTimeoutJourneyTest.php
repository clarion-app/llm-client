<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Q-12, US4-2: the named server takes longer than the provider type's time
 * limit. The request fails as `timed_out` with the fixed sentence, is sent
 * exactly once (no retry, FR-003), records nothing and contacts no other
 * server.
 */
class OneShotTimeoutJourneyTest extends TestCase
{
    use OneShotJourney;

    private const TIMED_OUT_SENTENCE = 'The model server did not answer in time.';

    private const SLEEP_SECONDS = 3;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'llm-client.run_trace.enabled' => true,
            'llm-client.providers.openai.timeout' => 1,
        ]);
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'Too late to matter.',
            'sleep' => self::SLEEP_SECONDS,
        ]);
    }

    #[Test]
    public function a_server_slower_than_the_limit_times_out_once_and_leaves_nothing_behind(): void
    {
        $recordsBefore = UsageRecord::query()->count();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $startedAt = microtime(true);
        $result = $this->oneShot()->ask($this->request());
        $elapsed = microtime(true) - $startedAt;

        $this->assertFalse($result->succeeded(), 'a late answer is not an answer');
        $this->assertSame(OneShotFailureKind::TimedOut, $result->failureKind);
        $this->assertSame(self::TIMED_OUT_SENTENCE, $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);
        $this->assertLessThan(
            self::SLEEP_SECONDS,
            $elapsed,
            'the call gave up at the 1 s limit instead of waiting for the slow answer',
        );

        // The stand-in serves one request at a time: a retry sent after the
        // time-out would only be accepted (and logged) once the first sleep is
        // over, so wait past it before counting.
        $this->waitPastSleepOfFirstRequest();

        $requests = $this->namedStandIn->requests();
        $this->assertCount(
            1,
            $requests,
            'S must receive exactly one request (no retry): '.json_encode($requests, JSON_UNESCAPED_SLASHES),
        );
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame(self::ONE_SHOT_MODEL, $requests[0]['model']);

        $this->assertSame($recordsBefore, UsageRecord::query()->count(), 'no usage record was written');
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');

        $this->assertDecoyUntouched();

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $run = $newRuns->first();
        $this->assertSame(RunEndState::Failed, $run->end_state);
        $this->assertSame(self::TIMED_OUT_SENTENCE, $run->end_reason, 'the run ends with the same sentence');
    }

    private function waitPastSleepOfFirstRequest(): void
    {
        $requests = $this->namedStandIn->requests();
        $first = isset($requests[0]['at']) ? (float) $requests[0]['at'] : microtime(true);
        $until = $first + self::SLEEP_SECONDS + 1.0;
        while (microtime(true) < $until) {
            usleep(100000);
        }
    }

    /** Every row of the table, in a stable order, as plain arrays. */
    private function tableSnapshot(string $table): array
    {
        return DB::table($table)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }
}
