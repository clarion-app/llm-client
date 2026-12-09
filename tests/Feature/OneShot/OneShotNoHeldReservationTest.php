<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\CostReservation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Models\SpendingCeiling;
use ClarionApp\LlmClient\Services\BudgetGate;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use ClarionApp\LlmClient\ValueObjects\BudgetWorkKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\Fixtures\OneShotStandIn\OneShotStandIn;
use Tests\TestCase;

/**
 * Q-16 (US4-6, FR-012): a one-shot request that fails leaves no spending
 * reservation held, even when U has a stop-mode ceiling that is configured
 * but not reached.
 *
 * Each failure of T053-T057 and T059 is set up here on its own (unreachable,
 * timed out, 500, 401, unusable answers, input refusals, a redirect), each as
 * its own request or job: the scoped `BudgetGate` is forgotten before every
 * `ask()`, as a new request or job would get a new one. After each one,
 * `cost_reservations` has no `held` row and the `budget_reservation_ledger`
 * totals are what they were before.
 *
 * Green by construction while the one-shot is admitted with a null
 * conversation (research R2). The setting is one in which a reservation
 * *would* be held: U has an existing conversation whose model is priced, so
 * admitting that conversation places one (proved by the calibration test
 * below). That is what makes mutation E2 (T060) turn this file red.
 */
class OneShotNoHeldReservationTest extends TestCase
{
    use OneShotJourney;

    private const CEILING_AMOUNT = '50.00';

    private Conversation $existingConversation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);

        // U's own stop-mode ceiling, through the production service.
        $this->app->make(SpendingCeilingService::class)->upsert(
            BudgetScope::User,
            (string) $this->journeyUser->id,
            ['amount' => self::CEILING_AMOUNT, 'period_type' => 'month', 'enforcement_mode' => 'stop'],
        );

        // Prices for both the requested pair (S, M) and U's conversation
        // pair (D, decoy-model), so no estimate is ever unpriced.
        $prices = $this->app->make(ModelPriceService::class);
        $rates = [
            'reused_input_rate' => '0.30000000',
            'fresh_input_rate' => '3.00000000',
            'output_rate' => '15.00000000',
        ];
        $prices->setPrice(ProviderType::OpenAI->value, self::ONE_SHOT_MODEL, $rates, Carbon::now()->subHour());
        $prices->setPrice(ProviderType::OpenAI->value, self::DECOY_MODEL, $rates, Carbon::now()->subHour());

        // U's earlier conversation: what a conversation-scoped admission
        // would estimate and reserve against.
        $this->existingConversation = Conversation::create([
            'server_id' => (string) $this->decoyServer->id,
            'model' => self::DECOY_MODEL,
            'title' => 'An earlier chat',
            'user_id' => (string) $this->journeyUser->id,
        ]);
        Message::create([
            'conversation_id' => $this->existingConversation->id,
            'role' => 'user',
            'user' => $this->journeyUser->name,
            'content' => 'Tell me about my projects.',
        ]);

        $this->app->forgetScopedInstances();
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private function heldReservations(): array
    {
        return DB::table('cost_reservations')
            ->where('status', 'held')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * Non-zero reserved totals by scope. A ledger row inserted with a zero
     * total (the anchor row) is not a change in what is held.
     *
     * @return array<string, string>
     */
    private function ledgerTotals(): array
    {
        $totals = [];
        foreach (DB::table('budget_reservation_ledger')->get() as $row) {
            $total = bcadd((string) $row->reserved_total, '0', 10);
            if (bccomp($total, '0', 10) !== 0) {
                $totals[$row->scope_type.':'.$row->scope_id] = $total;
            }
        }
        ksort($totals);

        return $totals;
    }

    /** Ask as a request or job of its own, and check nothing is held after it. */
    private function assertFailsWithoutHolding(OneShotRequest $request, string $label): OneShotResult
    {
        $this->app->forgetScopedInstances();

        $heldBefore = $this->heldReservations();
        $ledgerBefore = $this->ledgerTotals();
        $this->assertSame([], $heldBefore, "{$label}: a reservation was already held before the request");

        $result = $this->oneShot()->ask($request);

        $this->assertFalse($result->succeeded(), "{$label}: the request was expected to fail");
        $this->assertNotNull($result->failureKind, "{$label}: a failure carries a kind");

        $held = $this->heldReservations();
        $this->assertSame(
            [],
            $held,
            "{$label}: a reservation is left held: ".json_encode($held, JSON_UNESCAPED_SLASHES),
        );
        $this->assertSame($ledgerBefore, $this->ledgerTotals(), "{$label}: the reservation ledger totals changed");

        return $result;
    }

    // ---------------------------------------------------------------
    // Calibration: the setting can hold a reservation
    // ---------------------------------------------------------------

    #[Test]
    public function calibration_admitting_us_existing_conversation_would_hold_a_reservation(): void
    {
        $ceiling = SpendingCeiling::query()
            ->where('scope_type', BudgetScope::User->value)
            ->where('scope_id', (string) $this->journeyUser->id)
            ->first();
        $this->assertNotNull($ceiling);
        $this->assertSame('stop', $ceiling->enforcement_mode instanceof \BackedEnum ? $ceiling->enforcement_mode->value : (string) $ceiling->enforcement_mode);

        // The admission mutation E2 adds to ask(): not refused (the ceiling
        // is not reached), and a reservation is held for U.
        $decision = $this->app->make(BudgetGate::class)->admit(
            (string) $this->journeyUser->id,
            BudgetWorkKind::SystemInitiated,
            (string) $this->existingConversation->id,
            self::ONE_SHOT_SOURCE,
        );

        $this->assertFalse($decision->isStop());
        $held = CostReservation::query()->where('status', 'held')->get();
        $this->assertCount(1, $held);
        $this->assertSame((string) $this->journeyUser->id, (string) $held->first()->user_id);
        $this->assertNotSame([], $this->ledgerTotals());
    }

    // ---------------------------------------------------------------
    // The failures of T053-T057 and T059
    // ---------------------------------------------------------------

    #[Test]
    public function an_unreachable_server_leaves_no_reservation_held(): void
    {
        $this->updateNamedServer(['server_url' => 'http://127.0.0.1:'.OneShotStandIn::freePort()]);

        $this->assertFailsWithoutHolding($this->request(), 'unreachable');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_timed_out_request_leaves_no_reservation_held(): void
    {
        config(['llm-client.providers.openai.timeout' => 1]);
        $this->namedStandIn->scenario(['answer' => 'text', 'text' => 'Too late.', 'sleep' => 3]);

        $this->assertFailsWithoutHolding($this->request(), 'timed out');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function server_errors_leave_no_reservation_held(): void
    {
        foreach ([500, 401] as $status) {
            $this->namedStandIn->scenario(['answer' => 'status', 'status' => $status, 'pad' => 400]);

            $this->assertFailsWithoutHolding($this->request(), "HTTP {$status}");
        }
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function unusable_answers_leave_no_reservation_held(): void
    {
        foreach (['empty_content', 'whitespace_content', 'no_choices', 'not_json', 'tool_calls_only'] as $answer) {
            $this->namedStandIn->scenario(['answer' => $answer]);

            $this->assertFailsWithoutHolding($this->request(), "unusable answer ({$answer})");
        }
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function input_refusals_leave_no_reservation_held(): void
    {
        $deletedUser = $this->makeUser('Deleted User');
        $deletedUser->delete();

        $deletedServer = $this->decoyServer->replicate();
        $deletedServer->name = 'Deleted Server';
        $deletedServer->save();
        $deletedServer->delete();

        $cases = [
            'empty user id' => $this->request(userId: ''),
            'unknown user' => $this->request(userId: '00000000-0000-4000-8000-000000000000'),
            'soft-deleted user' => $this->request(userId: (string) $deletedUser->id),
            'bad source' => $this->request(source: 'Project'),
            'source with trailing newline' => $this->request(source: "project-portfolio\n"),
            '65-character source' => $this->request(source: str_repeat('a', 65)),
            'empty server id' => $this->request(serverId: ''),
            'unknown server' => $this->request(serverId: '00000000-0000-4000-8000-000000000001'),
            'soft-deleted server' => $this->request(serverId: (string) $deletedServer->id),
            'empty model' => $this->request(model: ''),
            'whitespace model' => $this->request(model: "  \t"),
            'empty text' => $this->request(text: ''),
            'whitespace-only text' => $this->request(text: " \n\t "),
        ];

        foreach ($cases as $label => $request) {
            $this->assertFailsWithoutHolding($request, $label);
        }

        $this->assertSame([], $this->namedStandIn->requests());
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_redirect_leaves_no_reservation_held(): void
    {
        $target = $this->startStandIn();
        $this->namedStandIn->scenario([
            'answer' => 'redirect',
            'status' => 302,
            'location' => $target->url().'/v1/chat/completions',
        ]);

        $this->assertFailsWithoutHolding($this->request(), 'redirect (OpenAI-typed)');

        $this->useNamedServerType(ProviderType::Anthropic);
        $this->namedStandIn->scenario([
            'answer' => 'redirect',
            'status' => 302,
            'location' => $target->url().'/v1/messages',
        ]);

        $this->assertFailsWithoutHolding($this->request(), 'redirect (Anthropic-typed)');
        $this->assertDecoyUntouched();
    }
}
