<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\Fixtures\OneShotStandIn\OneShotStandIn;
use Tests\TestCase;

/**
 * Q-11, US4-1: the named server's address has nothing listening on it. The
 * request fails as `unreachable` with the fixed sentence, nothing is
 * recorded, no other server is tried, and the request's run is closed
 * `failed` with the same sentence.
 */
class OneShotUnreachableJourneyTest extends TestCase
{
    use OneShotJourney;

    private const UNREACHABLE_SENTENCE = 'The model server could not be reached.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);
    }

    #[Test]
    public function a_server_with_nothing_listening_is_unreachable_and_leaves_nothing_behind(): void
    {
        $this->updateNamedServer(['server_url' => 'http://127.0.0.1:'.OneShotStandIn::freePort()]);

        $recordsBefore = UsageRecord::query()->count();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertFalse($result->succeeded(), 'an unreachable server cannot answer');
        $this->assertSame(OneShotFailureKind::Unreachable, $result->failureKind);
        $this->assertSame(self::UNREACHABLE_SENTENCE, $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);

        $this->assertSame($recordsBefore, UsageRecord::query()->count(), 'no usage record was written');
        $this->assertSame(0, UsageRecord::query()->where('user_id', (string) $this->journeyUser->id)->count());
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');

        $this->assertDecoyUntouched();
        $this->assertSame([], $this->namedStandIn->requests(), "S's own stand-in, no longer its address, was contacted");

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $run = $newRuns->first();
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame(self::ONE_SHOT_SOURCE, $run->source);
        $this->assertNull($run->conversation_id);
        $this->assertSame((string) $this->journeyUser->id, (string) $run->user_id);
        $this->assertSame(RunEndState::Failed, $run->end_state);
        $this->assertSame(self::UNREACHABLE_SENTENCE, $run->end_reason, 'the run ends with the same sentence');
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
