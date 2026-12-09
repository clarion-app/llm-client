<?php

namespace Tests\Feature\OneShot;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\ModelPriceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * The usage record detail endpoint shows a one-shot (source) record's source
 * and server to its own user and to an operator, and nothing of it to anyone
 * else; another user's own totals never move because of it. A conversation
 * record shows the three new fields as null and every old field as before
 * (contracts/usage-record-detail.md, SC-007, Q-10, Q-22 detail half).
 */
class OneShotUsageRecordDetailTest extends TestCase
{
    use OneShotJourney;

    private const ANSWER = 'Clarion is a personal assistant written in PHP.';

    private const INPUT_TOKENS = 120;

    private const OUTPUT_TOKENS = 30;

    /** The detail response's keys, in the contract's order. */
    private const DETAIL_KEYS = [
        'currency',
        'id',
        'conversation_id',
        'source',
        'server_id',
        'server_name',
        'user_id',
        'agent_id',
        'model',
        'provider_type',
        'input_tokens',
        'reused_input_tokens',
        'fresh_input_tokens',
        'output_tokens',
        'cost',
        'created_at',
    ];

    private const COST_KEYS = [
        'unpriced',
        'estimated',
        'reused_input_cost',
        'fresh_input_cost',
        'output_cost',
        'total_cost',
    ];

    private User $operator;

    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->makeUser('Operator O');
        $this->otherUser = $this->makeUser('Other User V');
        config(['llm-client.cost.operator_user_ids' => [(string) $this->operator->id]]);

        $this->app->make(ModelPriceService::class)->setPrice(
            $this->namedProviderType(),
            self::ONE_SHOT_MODEL,
            [
                'reused_input_rate' => '0.30000000',
                'fresh_input_rate' => '3.00000000',
                'output_rate' => '15.00000000',
            ],
            Carbon::now()->subHour(),
        );

        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => self::ANSWER,
            'usage' => 'full',
            'input_tokens' => self::INPUT_TOKENS,
            'output_tokens' => self::OUTPUT_TOKENS,
        ]);
    }

    private function namedProviderType(): string
    {
        $type = $this->namedServer->provider_type;

        return $type instanceof ProviderType ? $type->value : (string) $type;
    }

    private function detailUrl(string $id): string
    {
        return '/api/clarion-app/llm-client/usage-records/'.$id;
    }

    private function rollupUrl(string $path): string
    {
        $today = Carbon::now()->toDateString();
        $from = Carbon::now()->subDays(30)->toDateString();

        return '/api/clarion-app/llm-client/cost-rollups/'.$path
            .(str_contains($path, '?') ? '&' : '?')
            ."from={$from}&to={$today}";
    }

    private function dayUrl(string $path): string
    {
        $today = Carbon::now()->toDateString();

        return '/api/clarion-app/llm-client/cost-rollups/'.$path."?from={$today}&to={$today}";
    }

    /** U's request through the real service; returns the one source record it wrote. */
    private function askAsJourneyUser(): UsageRecord
    {
        $before = UsageRecord::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the one-shot request must be answered for its record to be read; failure: '
                .($result->failureKind?->value ?? 'none').' / '.($result->reason ?? ''),
        );
        $this->assertSame(self::ANSWER, $result->text);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received exactly one request');
        $this->assertDecoyUntouched();

        $new = UsageRecord::query()->whereNotIn('id', $before)->get();
        $this->assertCount(1, $new, 'exactly one usage record was written');
        $record = $new->first();
        $this->assertSame((string) $result->usageRecordId, (string) $record->id);
        $this->assertSame(self::ONE_SHOT_SOURCE, $record->source);

        return $record;
    }

    /** Conversation work for $user through the real metrics path. */
    private function recordConversationWork(User $user, string $title = 'Conversation work'): UsageRecord
    {
        $conversation = Conversation::create([
            'user_id' => (string) $user->id,
            'server_id' => (string) $this->namedServer->id,
            'model' => self::ONE_SHOT_MODEL,
            'title' => $title,
        ]);

        (new MetricsRecorder())->recordUsage(
            conversationId: (string) $conversation->id,
            userId: (string) $user->id,
            attemptGroupId: (string) Str::uuid(),
            providerUsage: [
                'prompt_tokens' => 200,
                'completion_tokens' => 50,
                'total_tokens' => 250,
                'cache_read_input_tokens' => 40,
            ],
            inputText: 'input text',
            outputText: 'output text',
            model: self::ONE_SHOT_MODEL,
            providerType: $this->namedProviderType(),
            agentId: (string) Str::uuid(),
        );

        $records = UsageRecord::query()->where('conversation_id', (string) $conversation->id)->get();
        $this->assertCount(1, $records, 'recordUsage() wrote the conversation record');

        return $records->first();
    }

    /**
     * The fields the endpoint showed before this feature, computed from the
     * stored record exactly as the existing contract describes them.
     *
     * @return array<string, mixed>
     */
    private function oldFields(UsageRecord $record): array
    {
        $record = $record->fresh();

        return [
            'currency' => config('llm-client.cost.currency'),
            'id' => (string) $record->id,
            'conversation_id' => $record->conversation_id === null ? null : (string) $record->conversation_id,
            'user_id' => (string) $record->user_id,
            'agent_id' => $record->agent_id === null ? null : (string) $record->agent_id,
            'model' => $record->model,
            'provider_type' => $record->provider_type,
            'input_tokens' => $record->input_tokens,
            'reused_input_tokens' => $record->reused_input_tokens,
            'fresh_input_tokens' => $record->fresh_input_tokens,
            'output_tokens' => $record->output_tokens,
            'cost' => [
                'unpriced' => $record->cost_unpriced,
                'estimated' => $record->cost_estimated,
                'reused_input_cost' => $record->reused_input_cost,
                'fresh_input_cost' => $record->fresh_input_cost,
                'output_cost' => $record->output_cost,
                'total_cost' => $record->total_cost,
            ],
            'created_at' => Carbon::parse($record->created_at)->toJSON(),
        ];
    }

    /** @param array<string, mixed> $body */
    private function assertDetailShape(array $body): void
    {
        $this->assertSame(
            self::DETAIL_KEYS,
            array_keys($body),
            'the detail holds every existing field plus source, server_id and server_name after conversation_id',
        );
        $this->assertSame(self::COST_KEYS, array_keys($body['cost']));
    }

    /** @param array<string, mixed> $body */
    private function assertOldFieldsUnchanged(UsageRecord $record, array $body): void
    {
        $expected = $this->oldFields($record);
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $body, "existing field {$key} is still present");
            $this->assertSame($value, $body[$key], "existing field {$key} keeps its value");
        }
    }

    /** @param array<string, mixed> $body */
    private function assertShowsSource(UsageRecord $record, array $body): void
    {
        $this->assertDetailShape($body);
        $this->assertNull($body['conversation_id']);
        $this->assertSame(self::ONE_SHOT_SOURCE, $body['source']);
        $this->assertSame((string) $this->namedServer->id, $body['server_id']);
        $this->assertSame('Named Server S', $body['server_name']);
        $this->assertSame((string) $this->journeyUser->id, $body['user_id']);
        $this->assertNull($body['agent_id']);
        $this->assertSame(self::ONE_SHOT_MODEL, $body['model']);
        $this->assertSame(self::INPUT_TOKENS, $body['input_tokens']);
        $this->assertSame(self::OUTPUT_TOKENS, $body['output_tokens']);
        $this->assertFalse($body['cost']['unpriced'], 'the source record was priced');
        $this->assertNotNull($body['cost']['total_cost']);
        $this->assertOldFieldsUnchanged($record, $body);
    }

    #[Test]
    public function the_owner_sees_the_source_record_with_its_source_and_server(): void
    {
        $record = $this->askAsJourneyUser();

        $response = $this->actingAs($this->journeyUser)->getJson($this->detailUrl((string) $record->id));

        $response->assertStatus(200);
        $this->assertShowsSource($record, $response->json());
    }

    #[Test]
    public function an_operator_sees_the_source_record_with_its_source_and_server(): void
    {
        $record = $this->askAsJourneyUser();

        $response = $this->actingAs($this->operator)->getJson($this->detailUrl((string) $record->id));

        $response->assertStatus(200);
        $this->assertShowsSource($record, $response->json());
    }

    #[Test]
    public function another_user_is_refused_the_source_record(): void
    {
        $record = $this->askAsJourneyUser();

        $response = $this->actingAs($this->otherUser)->getJson($this->detailUrl((string) $record->id));

        $response->assertStatus(403);
        $this->assertSame(['message' => 'Forbidden'], $response->json());
    }

    #[Test]
    public function an_unknown_record_id_is_not_found_once_source_records_exist(): void
    {
        $this->askAsJourneyUser();

        $this->actingAs($this->journeyUser)
            ->getJson($this->detailUrl((string) Str::uuid()))
            ->assertStatus(404);
        $this->actingAs($this->operator)
            ->getJson($this->detailUrl((string) Str::uuid()))
            ->assertStatus(404);
    }

    #[Test]
    public function another_users_list_and_own_figures_do_not_move_because_of_a_source_request(): void
    {
        $this->recordConversationWork($this->otherUser, 'V conversation');
        $vId = (string) $this->otherUser->id;

        $vSummariesBefore = DB::table('cost_summaries')->where('user_id', $vId)
            ->orderBy('entity_type')->orderBy('entity_id')->orderBy('period_date')
            ->get()->map(fn ($row) => (array) $row)->all();
        $listBefore = $this->actingAs($this->otherUser)->getJson($this->rollupUrl('users'));
        $listBefore->assertStatus(200);
        $totalBefore = $this->actingAs($this->otherUser)->getJson($this->rollupUrl('users/'.$vId));
        $totalBefore->assertStatus(200);
        $dayBefore = $this->actingAs($this->otherUser)->getJson($this->dayUrl('users/'.$vId));
        $dayBefore->assertStatus(200);
        $this->assertSame(1, (int) $dayBefore->json('request_count'), 'V has its own conversation work today');

        $record = $this->askAsJourneyUser();

        // U's source request is counted for U, so the comparison below is not vacuous.
        $operatorList = $this->actingAs($this->operator)->getJson($this->dayUrl('users'));
        $operatorList->assertStatus(200);
        $uRow = collect($operatorList->json('data'))->firstWhere('user_id', (string) $this->journeyUser->id);
        $this->assertNotNull($uRow, "U's source request appears in U's user total");
        $this->assertSame(1, (int) $uRow['request_count']);
        $this->assertSame((string) $record->user_id, (string) $this->journeyUser->id);

        $listAfter = $this->actingAs($this->otherUser)->getJson($this->rollupUrl('users'));
        $listAfter->assertStatus(200);
        $rows = $listAfter->json('data');
        $this->assertCount(1, $rows, "V's users list holds exactly one row");
        $this->assertSame($vId, $rows[0]['user_id'], "V's users list holds only V's own row");
        $this->assertSame($listBefore->json(), $listAfter->json(), "V's users list is identical before and after");

        $this->assertSame(
            $totalBefore->json(),
            $this->actingAs($this->otherUser)->getJson($this->rollupUrl('users/'.$vId))->json(),
            "V's own user total is identical before and after",
        );
        $this->assertSame(
            $dayBefore->json(),
            $this->actingAs($this->otherUser)->getJson($this->dayUrl('users/'.$vId))->json(),
            "V's own figure for the day is identical before and after",
        );
        $this->assertSame(
            $vSummariesBefore,
            DB::table('cost_summaries')->where('user_id', $vId)
                ->orderBy('entity_type')->orderBy('entity_id')->orderBy('period_date')
                ->get()->map(fn ($row) => (array) $row)->all(),
            "V's per-day summary rows are identical before and after",
        );

        $this->actingAs($this->otherUser)
            ->getJson($this->rollupUrl('users/'.$this->journeyUser->id))
            ->assertStatus(403);
    }

    #[Test]
    public function a_conversation_record_shows_the_new_fields_null_and_every_old_field_unchanged(): void
    {
        $conversationRecord = $this->recordConversationWork($this->journeyUser);
        $this->askAsJourneyUser();

        foreach ([$this->journeyUser, $this->operator] as $viewer) {
            $response = $this->actingAs($viewer)->getJson($this->detailUrl((string) $conversationRecord->id));
            $response->assertStatus(200);
            $body = $response->json();

            $this->assertDetailShape($body);
            $this->assertNotNull($body['conversation_id']);
            $this->assertNull($body['source'], 'a conversation record has no source');
            $this->assertNull($body['server_id'], 'a conversation record has no server id');
            $this->assertNull($body['server_name'], 'a conversation record has no server name');
            $this->assertOldFieldsUnchanged($conversationRecord, $body);
        }

        $this->actingAs($this->otherUser)
            ->getJson($this->detailUrl((string) $conversationRecord->id))
            ->assertStatus(403)
            ->assertExactJson(['message' => 'Forbidden']);
    }

    #[Test]
    public function the_detail_keeps_the_original_server_id_and_name_after_the_server_is_renamed_and_deleted(): void
    {
        $record = $this->askAsJourneyUser();
        $originalId = (string) $this->namedServer->id;

        $this->updateNamedServer(['name' => 'Renamed Server S2']);
        $this->namedServer->delete();
        $this->assertSoftDeleted(Server::withTrashed()->findOrFail($originalId));

        foreach ([$this->journeyUser, $this->operator] as $viewer) {
            $response = $this->actingAs($viewer)->getJson($this->detailUrl((string) $record->id));
            $response->assertStatus(200);
            $body = $response->json();

            $this->assertDetailShape($body);
            $this->assertSame(self::ONE_SHOT_SOURCE, $body['source']);
            $this->assertSame($originalId, $body['server_id'], 'the server id at write time');
            $this->assertSame('Named Server S', $body['server_name'], 'the server name at write time');
        }
    }
}
