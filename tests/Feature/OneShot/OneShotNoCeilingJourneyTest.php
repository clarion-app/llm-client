<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\SpendingCeiling;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Q-19 (US5-4, FR-017): with no ceiling applying to the user or the
 * installation, a one-shot request proceeds with no added spending check:
 * it is answered and recorded, and no reservation and no threshold
 * notification is written.
 */
class OneShotNoCeilingJourneyTest extends TestCase
{
    use OneShotJourney;

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'A tidy summary.',
            'input_tokens' => 120,
            'output_tokens' => 30,
        ]);
    }

    #[Test]
    public function with_no_ceiling_configured_the_request_proceeds_and_is_recorded_with_no_reservation(): void
    {
        $this->assertSame(0, DB::table('spending_ceilings')->count(), 'no ceiling is configured');

        $this->assertProceedsWithNoSpendingWrites();
    }

    #[Test]
    public function a_stop_ceiling_on_another_user_adds_no_check_to_this_users_request(): void
    {
        $otherUser = $this->makeUser('Other User V');
        $this->app->make(SpendingCeilingService::class)->upsert(
            BudgetScope::User,
            (string) $otherUser->id,
            ['amount' => '0.01', 'period_type' => 'day', 'enforcement_mode' => 'stop'],
        );
        $this->assertNull(
            $this->app->make(SpendingCeilingService::class)->resolveForUser((string) $this->journeyUser->id),
            'no ceiling applies to U',
        );
        $this->assertNull($this->app->make(SpendingCeilingService::class)->resolveInstallation());
        $this->assertSame(1, SpendingCeiling::query()->count());

        $this->assertProceedsWithNoSpendingWrites();
    }

    private function assertProceedsWithNoSpendingWrites(): void
    {
        $recordsBefore = UsageRecord::query()->pluck('id')->all();
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the request was not answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('A tidy summary.', $result->text);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();

        $newRecords = UsageRecord::query()->whereNotIn('id', $recordsBefore)->get();
        $this->assertCount(1, $newRecords, 'the request was recorded');
        $this->assertSame((string) $result->usageRecordId, (string) $newRecords->first()->id);
        $this->assertSame(self::ONE_SHOT_SOURCE, $newRecords->first()->source);
        $this->assertSame((string) $this->journeyUser->id, (string) $newRecords->first()->user_id);

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $this->assertSame(RunKind::SystemInitiated, $newRuns->first()->kind);
        $this->assertSame(RunEndState::Completed, $newRuns->first()->end_state);

        $this->assertSame(0, DB::table('cost_reservations')->count(), 'a cost_reservations row was written');
        $this->assertSame(
            0,
            DB::table('budget_threshold_notifications')->count(),
            'a threshold notification was written with no ceiling applying',
        );
    }
}
