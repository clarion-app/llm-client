<?php

namespace Tests\Feature\OneShot;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Exceptions\BudgetExceededException;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\CostReservation;
use ClarionApp\LlmClient\Models\SpendingCeiling;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\BudgetGate;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\OneShotFailures;
use ClarionApp\LlmClient\Services\RunTraceRecorder;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Q-17 (US5-1, US5-2, FR-016): a stop-mode ceiling that has been reached
 * refuses a one-shot request before anything is sent, exactly as it refuses
 * other system work. The app is told in the fixed sentence; neither S nor
 * the decoy D is contacted; no usage, no summary increment and no
 * reservation is written; the only trace is the one `stopped_early`
 * system run the gate's refusal path leaves for any system work.
 *
 * Spend is built through the real metrics path (MetricsRecorder against a
 * configured price), never written into cost_summaries by hand.
 */
class OneShotSpendingCeilingJourneyTest extends TestCase
{
    use OneShotJourney;

    /** Rate per million input tokens: one input token costs exactly 0.10. */
    private const FRESH_INPUT_RATE = '100000.00000000';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
        config(['llm-client.run_trace.enabled' => true]);

        // One price for (openai, M): what the conversation spend below and a
        // one-shot answer from S (OpenAI-typed) would both be charged.
        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            self::ONE_SHOT_MODEL,
            [
                'reused_input_rate' => '0.00000000',
                'fresh_input_rate' => self::FRESH_INPUT_RATE,
                'output_rate' => '0.00000000',
            ],
            Carbon::now()->subHour(),
        );

        // Should the request be (wrongly) sent, S answers normally.
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'A tidy summary.',
            'input_tokens' => 10,
            'output_tokens' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_reached_stop_mode_user_ceiling_refuses_the_request_before_anything_is_sent(): void
    {
        $this->declareCeiling(BudgetScope::User, (string) $this->journeyUser->id, '5.00');

        // 10.00 of U's own conversation spend: past the 5.00 ceiling.
        $this->recordConversationSpend($this->journeyUser, 100);
        $this->assertStopsSystemWorkFor((string) $this->journeyUser->id);

        $this->assertRefusedWithNothingSent();
    }

    #[Test]
    public function a_reached_stop_mode_installation_ceiling_refuses_the_request_for_any_user(): void
    {
        $this->declareCeiling(BudgetScope::Installation, SpendingCeiling::INSTALLATION_SCOPE_ID, '5.00');

        // The installation's spend comes from another user, V; U has spent
        // nothing and has no ceiling of their own.
        $otherUser = $this->makeUser('Other User V');
        $this->recordConversationSpend($otherUser, 100);
        $this->assertStopsSystemWorkFor((string) $this->journeyUser->id);

        $this->assertRefusedWithNothingSent();
    }

    #[Test]
    public function the_refusal_leaves_the_same_note_other_system_work_leaves(): void
    {
        $this->declareCeiling(BudgetScope::User, (string) $this->journeyUser->id, '5.00');
        $this->recordConversationSpend($this->journeyUser, 100);
        $this->newRequestBoundary();

        $runsBefore = AgentRun::query()->pluck('id')->all();
        $result = $this->oneShot()->ask($this->request());
        $this->assertSame(OneShotFailureKind::SpendingLimit, $result->failureKind);

        $oneShotRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $oneShotRuns, 'exactly one run was recorded for the refused request');
        $oneShotRun = $oneShotRuns->first();

        // Other system work for the same user with no conversation, refused
        // by the same ceiling in a later request.
        $this->newRequestBoundary();
        $runsBefore = AgentRun::query()->pluck('id')->all();
        $reached = false;
        try {
            $this->app->make(RunTraceRecorder::class)->traceSystemRun(
                'role-test',
                (string) $this->journeyUser->id,
                null,
                function () use (&$reached) {
                    $reached = true;
                },
            );
            $this->fail('the comparison system work was not refused');
        } catch (BudgetExceededException) {
            // Expected.
        }
        $this->assertFalse($reached);

        $otherRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $otherRuns);
        $otherRun = $otherRuns->first();

        $this->assertSame($otherRun->kind, $oneShotRun->kind);
        $this->assertSame($otherRun->end_state, $oneShotRun->end_state);
        $this->assertSame($otherRun->end_reason, $oneShotRun->end_reason);
        $this->assertNotEmpty($oneShotRun->end_reason);
        $this->assertSame((int) $otherRun->step_count, (int) $oneShotRun->step_count);
        $this->assertSame(self::ONE_SHOT_SOURCE, $oneShotRun->source);
        $this->assertSame('role-test', $otherRun->source);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function declareCeiling(BudgetScope $scope, string $scopeId, string $amount): SpendingCeiling
    {
        return $this->app->make(SpendingCeilingService::class)->upsert($scope, $scopeId, [
            'amount' => $amount,
            'period_type' => 'day',
            'enforcement_mode' => 'stop',
        ]);
    }

    /**
     * One completed conversation turn for $user costing $tokens x 0.10,
     * written by the real metrics path.
     */
    private function recordConversationSpend(User $user, int $tokens): void
    {
        $conversation = Conversation::create([
            'user_id' => (string) $user->id,
            'server_id' => (string) $this->namedServer->id,
            'model' => self::ONE_SHOT_MODEL,
            'title' => 'Spend conversation',
        ]);

        (new MetricsRecorder())->recordUsage(
            conversationId: (string) $conversation->id,
            userId: (string) $user->id,
            attemptGroupId: (string) Str::uuid(),
            providerUsage: [
                'prompt_tokens' => $tokens,
                'completion_tokens' => 0,
                'total_tokens' => $tokens,
            ],
            inputText: 'input',
            outputText: '',
            model: self::ONE_SHOT_MODEL,
            providerType: ProviderType::OpenAI->value,
        );

        $this->assertSame(
            1,
            UsageRecord::query()->where('conversation_id', (string) $conversation->id)->count(),
            'the conversation spend was recorded',
        );
    }

    /**
     * Ground the test: the ceiling as configured really stops system work
     * for this user now. evaluate() decides without writing anything.
     */
    private function assertStopsSystemWorkFor(string $userId): void
    {
        $this->newRequestBoundary();
        $this->assertTrue(
            $this->app->make(BudgetGate::class)->evaluate($userId)->isStop(),
            'the ceiling must already be reached before the request is made',
        );
        $this->newRequestBoundary();
    }

    /** End one simulated request or job and begin another. */
    private function newRequestBoundary(): void
    {
        $this->app->forgetScopedInstances();
    }

    private function assertRefusedWithNothingSent(): void
    {
        $recordsBefore = UsageRecord::query()->pluck('id')->all();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');
        $reservationsBefore = $this->tableSnapshot('cost_reservations');
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertInstanceOf(OneShotResult::class, $result);
        $this->assertFalse($result->succeeded(), 'a refused request was returned as a success');
        $this->assertSame(OneShotFailureKind::SpendingLimit, $result->failureKind);
        $this->assertSame(OneShotFailures::spendingLimit(), $result->reason);
        $this->assertSame('A spending limit has been reached, so the request was not sent.', $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);

        $this->assertSame([], $this->namedStandIn->requests(), 'S was contacted despite the refusal');
        $this->assertDecoyUntouched();

        $this->assertSame(
            0,
            UsageRecord::query()->whereNotIn('id', $recordsBefore)->count(),
            'a usage record was written for a refused request',
        );
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');
        $this->assertSame($reservationsBefore, $this->tableSnapshot('cost_reservations'), 'a reservation was written');
        $this->assertSame(
            0,
            CostReservation::query()->where('status', CostReservation::STATUS_HELD)->count(),
            'a reservation is left held',
        );

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run records the refusal');
        $run = $newRuns->first();
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame((string) $this->journeyUser->id, (string) $run->user_id);
        $this->assertNull($run->conversation_id);
        $this->assertSame(self::ONE_SHOT_SOURCE, $run->source);
        $this->assertSame(RunEndState::StoppedEarly, $run->end_state);
        $this->assertNotEmpty($run->end_reason, 'the run carries the ceiling reason');
        $this->assertSame(0, $run->steps()->count(), 'a refused request opened a step');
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
