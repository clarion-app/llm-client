<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Long values and later changes to the named server:
 *  - a 300-character multibyte model name reaches S in full, while the usage
 *    record keeps the requested name (not the name S reports back) cut to
 *    128 characters;
 *  - renaming and then soft-deleting S after the record exists leaves the
 *    record's `server_id` and `server_name` exactly as they were written.
 */
class OneShotLongValuesJourneyTest extends TestCase
{
    use OneShotJourney;

    /** 300 characters, each of them multibyte (2, 3 and 4 bytes in turn). */
    private static function longModel(): string
    {
        return str_repeat('é模🙂', 100);
    }

    /** A different 300-character multibyte name, as S reports it back. */
    private static function reportedModel(): string
    {
        return str_repeat('ß語🚀', 100);
    }

    private function assertAnswered(OneShotResult $result): void
    {
        $this->assertTrue(
            $result->succeeded(),
            'the request failed: '.($result->failureKind?->name ?? '').' '.($result->reason ?? ''),
        );
        $this->assertNotNull($result->usageRecordId, 'an answered request carries its usage record id');
    }

    #[Test]
    public function a_long_multibyte_model_is_sent_in_full_and_recorded_as_requested_cut_to_128(): void
    {
        $model = self::longModel();
        $reported = self::reportedModel();
        $this->assertSame(300, mb_strlen($model));
        $this->assertSame(300, mb_strlen($reported));
        $this->assertGreaterThan(300, strlen($model), 'the model name is multibyte');

        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'A tidy summary.',
            'input_tokens' => 120,
            'output_tokens' => 30,
            'model' => $reported,
        ]);

        $recordsBefore = UsageRecord::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request(model: $model));

        $this->assertAnswered($result);
        $this->assertSame('A tidy summary.', $result->text);

        $requests = $this->namedStandIn->requests();
        $this->assertCount(1, $requests, 'S was not contacted exactly once');
        $this->assertSame($model, $requests[0]['model'], 'the requested model name was not sent in full');
        $this->assertDecoyUntouched();

        $newRecords = UsageRecord::query()->whereNotIn('id', $recordsBefore)->get();
        $this->assertCount(1, $newRecords, 'exactly one usage record was written');
        $record = $newRecords->first();
        $this->assertSame($result->usageRecordId, (string) $record->id);

        $this->assertSame(mb_substr($model, 0, 128), $record->model);
        $this->assertSame(128, mb_strlen($record->model));
        $this->assertNotSame(mb_substr($reported, 0, 128), $record->model, 'the server-reported name was recorded');
        $this->assertSame(self::ONE_SHOT_SOURCE, $record->source);
        $this->assertNull($record->conversation_id);
        $this->assertSame((string) $this->journeyUser->id, (string) $record->user_id);
        $this->assertSame((string) $this->namedServer->id, (string) $record->server_id);
        $this->assertSame('Named Server S', $record->server_name);
    }

    #[Test]
    public function renaming_then_soft_deleting_the_server_leaves_the_record_as_written(): void
    {
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'A tidy summary.',
            'input_tokens' => 120,
            'output_tokens' => 30,
        ]);

        $serverId = (string) $this->namedServer->id;
        $originalName = $this->namedServer->name;
        $this->assertSame('Named Server S', $originalName);

        $result = $this->oneShot()->ask($this->request());

        $this->assertAnswered($result);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S was not contacted exactly once');
        $this->assertDecoyUntouched();

        $written = UsageRecord::query()->findOrFail($result->usageRecordId);
        $this->assertSame($serverId, (string) $written->server_id);
        $this->assertSame($originalName, $written->server_name);

        $this->updateNamedServer(['name' => 'Renamed Server S2']);
        $this->assertSame('Renamed Server S2', Server::query()->findOrFail($serverId)->name);

        $afterRename = UsageRecord::query()->findOrFail($result->usageRecordId);
        $this->assertSame($serverId, (string) $afterRename->server_id);
        $this->assertSame($originalName, $afterRename->server_name);

        $this->namedServer->delete();
        $this->assertNull(Server::query()->find($serverId), 'S is soft-deleted');
        $this->assertNotNull(Server::withTrashed()->find($serverId), 'S is kept as a soft-deleted row');

        $afterDelete = UsageRecord::query()->findOrFail($result->usageRecordId);
        $this->assertSame($serverId, (string) $afterDelete->server_id);
        $this->assertSame($originalName, $afterDelete->server_name);
        $this->assertSame(self::ONE_SHOT_SOURCE, $afterDelete->source);
        $this->assertSame(self::ONE_SHOT_MODEL, $afterDelete->model);
        $this->assertSame(
            $written->only(['user_id', 'model', 'provider_type', 'input_tokens', 'output_tokens', 'total_tokens', 'total_cost', 'created_at']),
            $afterDelete->only(['user_id', 'model', 'provider_type', 'input_tokens', 'output_tokens', 'total_tokens', 'total_cost', 'created_at']),
            'the record changed after S was renamed and soft-deleted',
        );
    }
}
