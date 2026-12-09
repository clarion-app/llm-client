<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\ModelPriceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * A one-shot request is costed by the same rules as conversation work: with
 * a price on file for (S's provider type, M) its costs are exactly what a
 * conversation record with the same token figures is charged, and without
 * one it is unpriced, as conversation work is.
 */
class OneShotPricingJourneyTest extends TestCase
{
    use OneShotJourney;

    private const INPUT_TOKENS = 1234;

    private const OUTPUT_TOKENS = 567;

    private const COST_FIELDS = [
        'model_price_id',
        'reused_input_cost',
        'fresh_input_cost',
        'output_cost',
        'total_cost',
        'cost_unpriced',
        'cost_estimated',
    ];

    private function setPrice(string $providerType, string $model, array $rates): void
    {
        $this->app->make(ModelPriceService::class)->setPrice(
            $providerType,
            $model,
            $rates,
            Carbon::now()->subHour(),
        );
    }

    /** S's stored provider type as the string usage records hold. */
    private function namedProviderType(): string
    {
        $type = $this->namedServer->provider_type;

        return $type instanceof ProviderType ? $type->value : (string) $type;
    }

    private function answerWithKnownTokens(): void
    {
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'Clarion is a personal assistant written in PHP.',
            'usage' => 'full',
            'input_tokens' => self::INPUT_TOKENS,
            'output_tokens' => self::OUTPUT_TOKENS,
        ]);
    }

    /**
     * The conversation record the real metrics path writes for the same
     * tokens, provider type and model: the expectation for the one-shot
     * record's cost fields.
     */
    private function conversationRecordForSameFigures(): UsageRecord
    {
        $conversation = Conversation::create([
            'user_id' => (string) $this->journeyUser->id,
            'server_id' => (string) $this->namedServer->id,
            'model' => self::ONE_SHOT_MODEL,
            'title' => 'Expectation conversation',
        ]);

        (new MetricsRecorder())->recordUsage(
            conversationId: (string) $conversation->id,
            userId: (string) $this->journeyUser->id,
            attemptGroupId: (string) Str::uuid(),
            providerUsage: [
                'prompt_tokens' => self::INPUT_TOKENS,
                'completion_tokens' => self::OUTPUT_TOKENS,
                'total_tokens' => self::INPUT_TOKENS + self::OUTPUT_TOKENS,
            ],
            inputText: self::ONE_SHOT_INSTRUCTIONS."\n".self::ONE_SHOT_TEXT,
            outputText: 'Clarion is a personal assistant written in PHP.',
            model: self::ONE_SHOT_MODEL,
            providerType: $this->namedProviderType(),
        );

        $records = UsageRecord::query()->where('conversation_id', (string) $conversation->id)->get();
        $this->assertCount(1, $records, 'recordUsage() wrote the expectation record');

        return $records->first();
    }

    private function askAndFetchSourceRecord(): UsageRecord
    {
        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the one-shot request must succeed for its cost to be checked; failure: '
                .($result->failureKind?->value ?? 'none').' / '.($result->reason ?? ''),
        );
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received exactly one request');
        $this->assertDecoyUntouched();

        $records = UsageRecord::query()->where('source', self::ONE_SHOT_SOURCE)->get();
        $this->assertCount(1, $records, 'exactly one source record was written');

        return $records->first();
    }

    /** @return array<string, mixed> */
    private function costFields(UsageRecord $record): array
    {
        $fields = [];
        foreach (self::COST_FIELDS as $field) {
            $value = $record->getAttribute($field);
            $fields[$field] = $field === 'model_price_id' && $value !== null ? (string) $value : $value;
        }

        return $fields;
    }

    #[Test]
    public function with_a_price_on_file_the_costs_equal_what_conversation_work_is_charged(): void
    {
        $providerType = $this->namedProviderType();
        $this->assertSame(ProviderType::OpenAI->value, $providerType);

        $this->setPrice($providerType, self::ONE_SHOT_MODEL, [
            'reused_input_rate' => '0.37000000',
            'fresh_input_rate' => '2.13000000',
            'output_rate' => '7.91000000',
        ]);
        // Prices for neighbouring pairs, which must not be the one applied.
        $this->setPrice(ProviderType::Anthropic->value, self::ONE_SHOT_MODEL, [
            'reused_input_rate' => '1.00000000',
            'fresh_input_rate' => '50.00000000',
            'output_rate' => '90.00000000',
        ]);
        $this->setPrice($providerType, self::DECOY_MODEL, [
            'reused_input_rate' => '1.00000000',
            'fresh_input_rate' => '40.00000000',
            'output_rate' => '80.00000000',
        ]);

        $expected = $this->conversationRecordForSameFigures();
        $this->assertFalse((bool) $expected->cost_unpriced, 'the expectation record was priced');
        $this->assertNotNull($expected->total_cost);
        $this->assertSame(1, bccomp((string) $expected->total_cost, '0', 10), 'the expectation cost is not zero');

        $this->answerWithKnownTokens();
        $record = $this->askAndFetchSourceRecord();

        $this->assertSame(self::INPUT_TOKENS, (int) $record->input_tokens);
        $this->assertSame(self::OUTPUT_TOKENS, (int) $record->output_tokens);
        $this->assertSame($providerType, $record->provider_type);
        $this->assertSame(self::ONE_SHOT_MODEL, $record->model);

        $this->assertSame($this->costFields($expected), $this->costFields($record));
    }

    #[Test]
    public function without_a_price_the_request_is_unpriced_as_conversation_work_is(): void
    {
        $providerType = $this->namedProviderType();

        // Prices exist, but none for (S's provider type, M).
        $this->setPrice(ProviderType::Anthropic->value, self::ONE_SHOT_MODEL, [
            'reused_input_rate' => '1.00000000',
            'fresh_input_rate' => '50.00000000',
            'output_rate' => '90.00000000',
        ]);
        $this->setPrice($providerType, self::DECOY_MODEL, [
            'reused_input_rate' => '1.00000000',
            'fresh_input_rate' => '40.00000000',
            'output_rate' => '80.00000000',
        ]);

        $expected = $this->conversationRecordForSameFigures();

        $this->answerWithKnownTokens();
        $record = $this->askAndFetchSourceRecord();

        $this->assertTrue((bool) $record->cost_unpriced);
        $this->assertNull($record->model_price_id);
        $this->assertNull($record->reused_input_cost);
        $this->assertNull($record->fresh_input_cost);
        $this->assertNull($record->output_cost);
        $this->assertNull($record->total_cost);
        $this->assertFalse((bool) $record->cost_estimated);

        $this->assertSame($this->costFields($expected), $this->costFields($record));
    }
}
