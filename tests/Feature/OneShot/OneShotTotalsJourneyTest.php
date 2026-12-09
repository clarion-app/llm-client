<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\CostSummary;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Models\UsageSummary;
use ClarionApp\LlmClient\Services\BudgetLedger;
use ClarionApp\LlmClient\Services\CostRollupQuery;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\ModelPriceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Q-9 / SC-005: a source request counts in the user's total and in the
 * installation total, and in nothing keyed by conversation or agent.
 *
 * Price on file for (openai, M): 10 per million fresh input tokens and 10
 * per million output tokens, so conversation work of 1000 + 1000 tokens
 * costs 0.02 and a one-shot answer of 500 + 500 tokens costs 0.01.
 */
class OneShotTotalsJourneyTest extends TestCase
{
    use OneShotJourney;

    private string $day;

    private string $conversationId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);

        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            self::ONE_SHOT_MODEL,
            [
                'reused_input_rate' => '0.00000000',
                'fresh_input_rate' => '10.00000000',
                'output_rate' => '10.00000000',
            ],
            Carbon::now()->subHour(),
        );

        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'Clarion is a personal assistant written in PHP.',
            'usage' => 'full',
            'input_tokens' => 500,
            'output_tokens' => 500,
        ]);

        $this->conversationId = $this->recordConversationWork();
    }

    /** Conversation work for U through the real metrics path: 0.02, one request, no agent. */
    private function recordConversationWork(): string
    {
        $conversation = Conversation::create([
            'user_id' => (string) $this->journeyUser->id,
            'server_id' => (string) $this->namedServer->id,
            'model' => self::ONE_SHOT_MODEL,
            'title' => 'Earlier conversation',
        ]);

        (new MetricsRecorder())->recordUsage(
            conversationId: (string) $conversation->id,
            userId: (string) $this->journeyUser->id,
            attemptGroupId: (string) Str::uuid(),
            providerUsage: [
                'prompt_tokens' => 1000,
                'completion_tokens' => 1000,
                'total_tokens' => 2000,
            ],
            inputText: 'Hello there.',
            outputText: 'Hello back.',
            model: self::ONE_SHOT_MODEL,
            providerType: ProviderType::OpenAI->value,
        );

        $record = UsageRecord::query()->where('conversation_id', (string) $conversation->id)->sole();
        $this->assertSame(0, bccomp((string) $record->total_cost, '0.02', 10), 'the conversation work cost 0.02');
        $this->day = Carbon::parse($record->created_at)->toDateString();

        return (string) $conversation->id;
    }

    private function rollups(): CostRollupQuery
    {
        return $this->app->make(CostRollupQuery::class);
    }

    private function askOnce(): UsageRecord
    {
        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the one-shot request must succeed for totals to be checked; failure: '
                .($result->failureKind?->value ?? 'none').' / '.($result->reason ?? ''),
        );
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received exactly one request');
        $this->assertDecoyUntouched();

        $record = UsageRecord::query()->where('source', self::ONE_SHOT_SOURCE)->sole();
        $this->assertSame(0, bccomp((string) $record->total_cost, '0.01', 10), 'the source request cost 0.01');
        $this->assertSame(
            $this->day,
            Carbon::parse($record->created_at)->toDateString(),
            'both requests fall on the same day',
        );

        return $record;
    }

    private function assertTotal(string $expectedCost, int $expectedRequests, array $total, string $what): void
    {
        $this->assertSame(
            0,
            bccomp((string) $total['priced_cost_total'], $expectedCost, 10),
            "$what cost: expected $expectedCost, got ".$total['priced_cost_total'],
        );
        $this->assertSame($expectedRequests, $total['request_count'], "$what request count");
    }

    /** @return array<string, mixed>|null */
    private function usageSummaryRow(string $entityType, string $entityId): ?array
    {
        $row = DB::table('usage_summaries')
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->first();

        return $row === null ? null : (array) $row;
    }

    #[Test]
    public function user_and_installation_totals_include_the_source_request(): void
    {
        $userId = (string) $this->journeyUser->id;

        $this->assertTotal('0.02', 1, $this->rollups()->userTotal($userId, $this->day, $this->day, null, true), 'user total before');
        $this->assertTotal('0.02', 1, $this->rollups()->installationTotal($this->day, $this->day), 'installation total before');

        $this->askOnce();

        $this->assertTotal('0.03', 2, $this->rollups()->userTotal($userId, $this->day, $this->day, null, true), 'user total (operator view)');
        $this->assertTotal('0.03', 2, $this->rollups()->userTotal($userId, $this->day, $this->day, $userId, false), 'user total (own view)');
        $this->assertTotal('0.03', 2, $this->rollups()->installationTotal($this->day, $this->day), 'installation total');

        $userList = $this->rollups()->userList($this->day, $this->day, null, true);
        $this->assertCount(1, $userList, 'one user row in the operator list');
        $this->assertSame($userId, (string) $userList[0]['user_id']);
        $this->assertTotal('0.03', 2, $userList[0], 'user list row');
    }

    #[Test]
    public function conversation_totals_do_not_include_the_source_request(): void
    {
        $listBefore = $this->rollups()->conversationList($this->day, $this->day, null, true);
        $this->assertTotal('0.02', 1, $this->rollups()->conversationTotal($this->conversationId, $this->day, $this->day, null, true), 'conversation total before');

        $this->askOnce();

        $this->assertTotal('0.02', 1, $this->rollups()->conversationTotal($this->conversationId, $this->day, $this->day, null, true), 'conversation total');
        $this->assertSame($listBefore, $this->rollups()->conversationList($this->day, $this->day, null, true), 'the conversation list changed');
        $this->assertSame(
            1,
            DB::table('cost_summaries')->where('entity_type', CostSummary::ENTITY_CONVERSATION)->count(),
            'a conversation cost row was written for the source request',
        );
    }

    #[Test]
    public function agent_totals_including_the_unattributed_bucket_are_unchanged(): void
    {
        $userId = (string) $this->journeyUser->id;
        $bucket = CostSummary::UNATTRIBUTED_AGENT_BUCKET;

        $operatorListBefore = $this->rollups()->agentList($this->day, $this->day, null, true);
        $ownListBefore = $this->rollups()->agentList($this->day, $this->day, $userId, false);
        $bucketBefore = $this->rollups()->agentTotal($bucket, $this->day, $this->day, null, true);
        $ownBucketBefore = $this->rollups()->agentTotal($bucket, $this->day, $this->day, $userId, false);

        // The conversation work had no agent, so it is in the bucket: the
        // comparison below is against a non-empty figure.
        $this->assertTotal('0.02', 1, $bucketBefore, 'unattributed bucket before');
        $this->assertCount(1, $operatorListBefore);
        $this->assertSame('unattributed', $operatorListBefore[0]['agent_id']);

        $this->askOnce();

        $this->assertSame($operatorListBefore, $this->rollups()->agentList($this->day, $this->day, null, true), 'operator agent list changed');
        $this->assertSame($ownListBefore, $this->rollups()->agentList($this->day, $this->day, $userId, false), 'own agent list changed');
        $this->assertSame($bucketBefore, $this->rollups()->agentTotal($bucket, $this->day, $this->day, null, true), 'unattributed bucket changed');
        $this->assertSame($ownBucketBefore, $this->rollups()->agentTotal($bucket, $this->day, $this->day, $userId, false), 'own unattributed bucket changed');
        $this->assertSame(
            1,
            DB::table('cost_summaries')->where('entity_type', CostSummary::ENTITY_AGENT)->count(),
            'an agent cost row was written for the source request',
        );
    }

    #[Test]
    public function usage_summaries_count_the_user_row_and_leave_the_conversation_row(): void
    {
        $userId = (string) $this->journeyUser->id;

        $userBefore = $this->usageSummaryRow(UsageSummary::ENTITY_USER, $userId);
        $conversationBefore = $this->usageSummaryRow(UsageSummary::ENTITY_CONVERSATION, $this->conversationId);
        $this->assertNotNull($userBefore);
        $this->assertNotNull($conversationBefore);
        $this->assertSame(1, (int) $userBefore['request_count']);

        $this->askOnce();

        $userAfter = $this->usageSummaryRow(UsageSummary::ENTITY_USER, $userId);
        $this->assertSame((int) $userBefore['request_count'] + 1, (int) $userAfter['request_count'], 'user request count +1');
        $this->assertSame((int) $userBefore['input_tokens'] + 500, (int) $userAfter['input_tokens'], 'user input tokens');
        $this->assertSame((int) $userBefore['output_tokens'] + 500, (int) $userAfter['output_tokens'], 'user output tokens');
        $this->assertSame((int) $userBefore['total_tokens'] + 1000, (int) $userAfter['total_tokens'], 'user total tokens');

        $this->assertSame(
            $conversationBefore,
            $this->usageSummaryRow(UsageSummary::ENTITY_CONVERSATION, $this->conversationId),
            'the conversation usage summary changed',
        );
        $this->assertSame(
            1,
            DB::table('usage_summaries')->where('entity_type', UsageSummary::ENTITY_CONVERSATION)->count(),
            'a conversation usage summary row was written for the source request',
        );
    }

    #[Test]
    public function the_budget_ledger_counts_the_source_spend(): void
    {
        $userId = (string) $this->journeyUser->id;

        $ledger = $this->app->make(BudgetLedger::class);
        $ledger->forget();
        $before = $ledger->forUser($userId, 'day');
        $this->assertTrue($before->available);
        $this->assertSame(0, bccomp((string) $before->amount, '0.02', 10));
        $this->assertSame(1, $before->requestCount);

        $this->askOnce();

        $ledger = $this->app->make(BudgetLedger::class);
        $ledger->forget();
        $user = $ledger->forUser($userId, 'day');
        $this->assertTrue($user->available);
        $this->assertSame(0, bccomp((string) $user->amount, '0.03', 10), 'user ledger amount: '.$user->amount);
        $this->assertSame(2, $user->requestCount);

        $installation = $ledger->forInstallation('day');
        $this->assertTrue($installation->available);
        $this->assertSame(0, bccomp((string) $installation->amount, '0.03', 10), 'installation ledger amount: '.$installation->amount);
        $this->assertSame(2, $installation->requestCount);
    }
}
