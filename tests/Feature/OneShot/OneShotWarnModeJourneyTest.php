<?php

namespace Tests\Feature\OneShot;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Events\SpendingCeilingReached;
use ClarionApp\LlmClient\Events\SpendingThresholdWarned;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\CostReservation;
use ClarionApp\LlmClient\Models\SpendingCeiling;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\BudgetGate;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use ClarionApp\LlmClient\ValueObjects\BudgetWorkKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Q-18 (US5-3, FR-017): under a warn-mode ceiling a one-shot request is
 * never refused; it proceeds and is recorded, and the threshold warning it
 * causes is raised once, exactly as it is raised when a conversation
 * request crosses the same threshold.
 *
 * The expectation is not written by hand: a second user V crosses the same
 * user-default threshold with a conversation turn through the real metrics
 * path (the observable ApproachWarningJourneyTest asserts on), and the
 * one-shot crossing for U must produce the same events, the same payloads
 * and the same latch rows, U in place of V.
 *
 * Price: one input token of (openai, M) costs exactly 0.10, output is free,
 * so S's answer of 100 input tokens costs 10.00 whatever output count is
 * recorded.
 */
class OneShotWarnModeJourneyTest extends TestCase
{
    use OneShotJourney;

    /** Rate per million input tokens: one input token costs exactly 0.10. */
    private const FRESH_INPUT_RATE = '100000.00000000';

    private User $conversationUser;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
        config(['llm-client.run_trace.enabled' => true]);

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

        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'A tidy summary.',
            'usage' => 'full',
            'input_tokens' => 100,
            'output_tokens' => 7,
        ]);

        $this->conversationUser = $this->makeUser('Conversation User V');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_request_crossing_a_warn_mode_threshold_proceeds_and_warns_once_as_a_conversation_request_does(): void
    {
        // 40.00 warn-mode ceiling for every user, approach threshold 0.50:
        // the warning is due at 20.00.
        $this->declareCeiling(BudgetScope::UserDefault, SpendingCeiling::INSTALLATION_SCOPE_ID, '40.00', '0.50');

        Event::fake([SpendingThresholdWarned::class, SpendingCeilingReached::class]);

        // Both users start at 10.00, below the threshold.
        $this->recordConversationSpend($this->conversationUser, 100);
        $this->recordConversationSpend($this->journeyUser, 100);
        Event::assertNotDispatched(SpendingThresholdWarned::class);
        Event::assertNotDispatched(SpendingCeilingReached::class);

        // The expectation: V's conversation request crosses 20.00.
        $this->newRequestBoundary();
        $this->conversationRequestCrossing($this->conversationUser, 100);
        $expectedEvents = $this->eventsFor((string) $this->conversationUser->id);
        $this->assertNotEmpty($expectedEvents, 'the conversation crossing raised a warning');

        // The one-shot request carries U across the same threshold.
        $this->newRequestBoundary();
        $recordsBefore = UsageRecord::query()->pluck('id')->all();
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'a warn-mode ceiling refused or failed the request: '
                .($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('A tidy summary.', $result->text);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();

        $newRecords = UsageRecord::query()->whereNotIn('id', $recordsBefore)->get();
        $this->assertCount(1, $newRecords, 'the request was recorded');
        $this->assertSame(self::ONE_SHOT_SOURCE, $newRecords->first()->source);
        $this->assertSame(0, bccomp((string) $newRecords->first()->total_cost, '10.00', 10));

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns);
        $this->assertSame(RunKind::SystemInitiated, $newRuns->first()->kind);
        $this->assertSame(RunEndState::Completed, $newRuns->first()->end_state);

        $actualEvents = $this->eventsFor((string) $this->journeyUser->id);
        $this->assertCount(1, $actualEvents, 'the warning is raised exactly once');
        $this->assertSame(
            $expectedEvents,
            $actualEvents,
            'the one-shot crossing raised something other than what a conversation crossing raises',
        );

        $this->assertSame(
            $this->latchRowsFor((string) $this->conversationUser->id),
            $this->latchRowsFor((string) $this->journeyUser->id),
            'the latch rows differ from the conversation crossing',
        );

        $this->assertSame(
            0,
            CostReservation::query()->where('status', CostReservation::STATUS_HELD)->count(),
            'a reservation is left held',
        );

        // A further request above the threshold (20.00 → 30.00, still under
        // the 40.00 ceiling) raises nothing more.
        $this->newRequestBoundary();
        $again = $this->oneShot()->ask($this->request());
        $this->assertTrue($again->succeeded(), 'the second request was refused or failed');
        $this->assertCount(1, $this->eventsFor((string) $this->journeyUser->id), 'the warning was raised twice');
        $this->assertCount(1, $this->latchRowsFor((string) $this->journeyUser->id));
    }

    #[Test]
    public function a_reached_warn_mode_ceiling_lets_the_request_through_and_records_it(): void
    {
        // 5.00 warn-mode ceiling on U, already exceeded at 10.00.
        $this->declareCeiling(BudgetScope::User, (string) $this->journeyUser->id, '5.00', '0.80');
        $this->recordConversationSpend($this->journeyUser, 100);

        $this->newRequestBoundary();
        $this->assertFalse(
            $this->app->make(BudgetGate::class)->evaluate((string) $this->journeyUser->id)->isStop(),
            'a warn-mode ceiling must not be a stop',
        );
        $this->newRequestBoundary();

        $recordsBefore = UsageRecord::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'a warn-mode ceiling refused or failed the request: '
                .($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();

        $newRecords = UsageRecord::query()->whereNotIn('id', $recordsBefore)->get();
        $this->assertCount(1, $newRecords, 'the request was recorded');
        $this->assertSame((string) $result->usageRecordId, (string) $newRecords->first()->id);
        $this->assertSame((string) $this->journeyUser->id, (string) $newRecords->first()->user_id);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function declareCeiling(BudgetScope $scope, string $scopeId, string $amount, string $threshold): SpendingCeiling
    {
        return $this->app->make(SpendingCeilingService::class)->upsert($scope, $scopeId, [
            'amount' => $amount,
            'period_type' => 'day',
            'enforcement_mode' => 'warn',
            'approach_threshold' => $threshold,
        ]);
    }

    private function conversationFor(User $user): Conversation
    {
        return Conversation::create([
            'user_id' => (string) $user->id,
            'server_id' => (string) $this->namedServer->id,
            'model' => self::ONE_SHOT_MODEL,
            'title' => 'Spend conversation',
        ]);
    }

    /** One completed conversation turn costing $tokens x 0.10, through the real metrics path. */
    private function recordConversationSpend(User $user, int $tokens, ?Conversation $conversation = null): void
    {
        $conversation ??= $this->conversationFor($user);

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
    }

    /**
     * A conversation request as the conversation path makes one: admitted
     * by the gate as interactive work for its conversation, then its usage
     * recorded by the metrics path.
     */
    private function conversationRequestCrossing(User $user, int $tokens): void
    {
        $conversation = $this->conversationFor($user);
        $this->app->make(BudgetGate::class)->admit((string) $user->id, BudgetWorkKind::Interactive, (string) $conversation->id);
        $this->recordConversationSpend($user, $tokens, $conversation);
    }

    /** End one simulated request or job and begin another. */
    private function newRequestBoundary(): void
    {
        $this->app->forgetScopedInstances();
    }

    /**
     * Every warning event dispatched about $userId, as class + broadcast
     * channels + payload, in dispatch order.
     *
     * @return list<array{class: string, channels: list<string>, payload: array<string, mixed>}>
     */
    private function eventsFor(string $userId): array
    {
        $events = [];
        foreach ([SpendingThresholdWarned::class, SpendingCeilingReached::class] as $class) {
            foreach (Event::dispatched($class) as $dispatch) {
                $event = $dispatch[0];
                if ($event->userId !== $userId) {
                    continue;
                }
                $events[] = [
                    'class' => $class,
                    'channels' => array_map(
                        fn ($channel) => str_replace($userId, '{user}', $channel->name),
                        $event->broadcastOn(),
                    ),
                    'payload' => $event->broadcastWith(),
                ];
            }
        }

        return $events;
    }

    /**
     * The latch rows about one user, without the fields that differ by
     * nature (row id, the user's own id, the moment of writing).
     *
     * @return list<array<string, mixed>>
     */
    private function latchRowsFor(string $userId): array
    {
        return DB::table('budget_threshold_notifications')
            ->where('scope_id', $userId)
            ->orderBy('kind')
            ->get()
            ->map(function ($row) {
                $row = (array) $row;
                unset($row['id'], $row['scope_id'], $row['created_at']);

                return $row;
            })
            ->all();
    }
}
