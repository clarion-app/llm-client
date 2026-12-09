<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\ModelPrice;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\UsageEstimator;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * When the named server leaves out some or all of its token counts, the
 * one-shot record fills the gaps the same way a conversation record does:
 * estimated from the text sent (instructions and text joined by a newline)
 * and the answer received, and flagged as estimates. With a price on file,
 * a cost built on an estimate is flagged as estimated.
 */
class OneShotTokenEstimateJourneyTest extends TestCase
{
    use OneShotJourney;

    private const ANSWER = 'Clarion is a personal assistant written in PHP.';

    private const REPORTED_INPUT = 120;

    private const REPORTED_OUTPUT = 30;

    private function priceOnFile(): ModelPrice
    {
        return ModelPrice::create([
            'provider_type' => ProviderType::OpenAI->value,
            'model' => self::ONE_SHOT_MODEL,
            'reused_input_rate' => '1.00000000',
            'fresh_input_rate' => '2.00000000',
            'output_rate' => '8.00000000',
            'effective_from' => Carbon::now()->subDay(),
            'effective_until' => null,
        ]);
    }

    /** Everything sent to the model, as the conversation path estimates it. */
    private function sentText(): string
    {
        return self::ONE_SHOT_INSTRUCTIONS."\n".self::ONE_SHOT_TEXT;
    }

    /** @return array<string, array{string, bool, bool}> */
    public static function partialUsage(): array
    {
        return [
            'no usage reported' => ['none', true, true],
            'input count only' => ['input', false, true],
            'output count only' => ['output', true, false],
        ];
    }

    #[Test]
    #[DataProvider('partialUsage')]
    public function missing_counts_are_estimated_from_the_sent_and_received_text_and_flagged(
        string $usage,
        bool $inputEstimated,
        bool $outputEstimated,
    ): void {
        $price = $this->priceOnFile();
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => self::ANSWER,
            'usage' => $usage,
            'input_tokens' => self::REPORTED_INPUT,
            'output_tokens' => self::REPORTED_OUTPUT,
        ]);

        $estimator = new UsageEstimator();
        $expectedInput = $inputEstimated ? $estimator->estimateInput($this->sentText()) : self::REPORTED_INPUT;
        $expectedOutput = $outputEstimated ? $estimator->estimateOutput(self::ANSWER) : self::REPORTED_OUTPUT;
        $this->assertNotSame(self::REPORTED_INPUT, $estimator->estimateInput($this->sentText()), 'the input estimate is distinguishable from the reported figure');
        $this->assertNotSame(self::REPORTED_OUTPUT, $estimator->estimateOutput(self::ANSWER), 'the output estimate is distinguishable from the reported figure');

        $recordsBefore = UsageRecord::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the request was answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame(self::ANSWER, $result->text);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received exactly one request');
        $this->assertDecoyUntouched();

        $newRecords = UsageRecord::query()->whereNotIn('id', $recordsBefore)->get();
        $this->assertCount(1, $newRecords, 'exactly one usage record was written');
        $record = $newRecords->first();
        $this->assertSame((string) $record->id, $result->usageRecordId);
        $this->assertSame(self::ONE_SHOT_SOURCE, $record->source);

        $this->assertSame($expectedInput, (int) $record->input_tokens);
        $this->assertSame($expectedOutput, (int) $record->output_tokens);
        $this->assertSame($expectedInput + $expectedOutput, (int) $record->total_tokens);
        $this->assertSame($inputEstimated, $record->input_estimated);
        $this->assertSame($outputEstimated, $record->output_estimated);

        $this->assertSame((string) $price->id, (string) $record->model_price_id);
        $this->assertFalse($record->cost_unpriced);
        $this->assertNotNull($record->total_cost);
        $this->assertTrue($record->cost_estimated, 'a cost built on an estimated count is flagged as estimated');
    }
}
