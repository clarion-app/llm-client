<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Q-14, US4-4: a 200 answer that carries no usable text (empty content,
 * whitespace-only content, no `choices`, a body that is not JSON, only
 * `tool_calls`) gives `unusable_answer` with its fixed sentence. Nothing is
 * recorded, the request is not repeated, and the request's run is closed
 * `failed` with the same sentence.
 */
class OneShotUnusableAnswerJourneyTest extends TestCase
{
    use OneShotJourney;

    private const SENTENCE = "The model server's answer could not be used.";

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);
    }

    public static function unusableAnswers(): array
    {
        return [
            'empty content' => ['empty_content'],
            'whitespace-only content' => ['whitespace_content'],
            'no choices' => ['no_choices'],
            'not JSON' => ['not_json'],
            'only tool_calls' => ['tool_calls_only'],
        ];
    }

    #[Test]
    #[DataProvider('unusableAnswers')]
    public function an_answer_without_usable_text_is_unusable_and_records_nothing(string $answer): void
    {
        $this->namedStandIn->scenario(['answer' => $answer]);

        $recordsBefore = UsageRecord::query()->count();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertCount(1, $this->namedStandIn->requests(), 'S was asked exactly once (no retry)');

        $this->assertFalse($result->succeeded(), "a '{$answer}' answer was returned as a success");
        $this->assertSame(OneShotFailureKind::UnusableAnswer, $result->failureKind);
        $this->assertSame(self::SENTENCE, $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);

        $this->assertSame($recordsBefore, UsageRecord::query()->count(), 'a usage record was written');
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $run = $newRuns->first();
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame(self::ONE_SHOT_SOURCE, $run->source);
        $this->assertSame((string) $this->journeyUser->id, (string) $run->user_id);
        $this->assertSame(RunEndState::Failed, $run->end_state);
        $this->assertSame(self::SENTENCE, $run->end_reason);

        $this->assertDecoyUntouched();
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
