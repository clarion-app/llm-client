<?php

namespace Tests\Unit\OneShot;

use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\CostReservation;
use ClarionApp\LlmClient\Models\CostSummary;
use ClarionApp\LlmClient\Models\ModelPrice;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Models\SpendingCeiling;
use ClarionApp\LlmClient\Models\UsageSummary;
use ClarionApp\LlmClient\Services\BudgetGate;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\Services\UsageEstimator;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use ClarionApp\LlmClient\ValueObjects\BudgetWorkKind;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The writer of a usage record that belongs to a calling app's source
 * rather than a conversation: it refuses an empty source, cuts the server
 * name it copies, estimates from everything that was sent, counts the spend
 * against the user only, and leaves other work's reservation alone.
 */
class RecordSourceUsageTest extends TestCase
{
    private string $userId;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));

        $this->userId = (string) Str::uuid();

        $this->server = Server::create([
            'name' => 'Stand-in Server',
            'server_url' => 'http://localhost:11434',
            'provider_type' => 'anthropic',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        DB::table('usage_records')->delete();
        DB::table('usage_summaries')->delete();
        DB::table('cost_summaries')->delete();
        DB::table('model_prices')->delete();
        DB::table('spending_ceilings')->delete();
        if (Schema::hasTable('cost_reservations')) {
            DB::table('cost_reservations')->delete();
        }
        if (Schema::hasTable('budget_reservation_ledger')) {
            DB::table('budget_reservation_ledger')->delete();
        }
        DB::table('agent_runs')->delete();
        DB::table('conversations')->delete();
        DB::table('llm_servers')->delete();

        parent::tearDown();
    }

    private function record(
        string $source = 'project-portfolio',
        ?Server $server = null,
        string $model = 'claude-sonnet-5',
        ?string $runId = null,
        array $providerUsage = ['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150],
        string $inputText = "Summarise the project.\nREADME text",
        string $outputText = 'A short summary.',
    ): ?string {
        return app(MetricsRecorder::class)->recordSourceUsage(
            userId: $this->userId,
            source: $source,
            server: $server ?? $this->server,
            model: $model,
            runId: $runId,
            providerUsage: $providerUsage,
            inputText: $inputText,
            outputText: $outputText,
        );
    }

    private function priceTheModel(): void
    {
        ModelPrice::create([
            'provider_type' => 'anthropic',
            'model' => 'claude-sonnet-5',
            'reused_input_rate' => '0.30000000',
            'fresh_input_rate' => '3.00000000',
            'output_rate' => '15.00000000',
            'effective_from' => Carbon::now()->subDay(),
            'effective_until' => null,
        ]);
    }

    #[Test]
    public function an_empty_source_returns_null_and_writes_nothing(): void
    {
        $this->priceTheModel();

        $id = $this->record(source: '');

        $this->assertNull($id);
        $this->assertSame(0, DB::table('usage_records')->count());
        $this->assertSame(0, DB::table('usage_summaries')->count());
        $this->assertSame(0, DB::table('cost_summaries')->count());
    }

    #[Test]
    public function a_server_name_longer_than_255_characters_is_written_cut_to_255(): void
    {
        $longName = str_repeat('é', 300);

        $unsaved = new Server([
            'name' => $longName,
            'server_url' => 'http://localhost:11434',
            'provider_type' => 'anthropic',
        ]);
        $unsaved->id = (string) Str::uuid();

        $id = $this->record(server: $unsaved);

        $this->assertNotNull($id);
        $row = DB::table('usage_records')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame(mb_substr($longName, 0, 255), $row->server_name);
        $this->assertSame(255, mb_strlen($row->server_name));
        $this->assertSame($unsaved->id, $row->server_id);
    }

    #[Test]
    public function without_provider_usage_the_estimate_comes_from_exactly_the_text_sent(): void
    {
        $instructions = 'You summarise software projects in one paragraph.';
        $text = 'README: a tool that scans project directories on several nodes.';
        $sent = $instructions."\n".$text;
        $answer = 'It scans project directories.';

        $estimator = new UsageEstimator();
        $this->assertNotSame(
            $estimator->estimateInput($text),
            $estimator->estimateInput($sent),
            'the two candidate strings must estimate differently for this test to tell them apart'
        );

        $id = $this->record(providerUsage: [], inputText: $sent, outputText: $answer);

        $this->assertNotNull($id);
        $row = DB::table('usage_records')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame($estimator->estimateInput($sent), (int) $row->input_tokens);
        $this->assertSame($estimator->estimateOutput($answer), (int) $row->output_tokens);
        $this->assertSame(
            $estimator->estimateInput($sent) + $estimator->estimateOutput($answer),
            (int) $row->total_tokens
        );
        $this->assertTrue((bool) $row->input_estimated);
        $this->assertTrue((bool) $row->output_estimated);
    }

    #[Test]
    public function a_valid_source_writes_one_record_and_increments_only_the_user_summaries(): void
    {
        $this->priceTheModel();
        $runId = (string) Str::uuid();

        $id = $this->record(runId: $runId);

        $this->assertNotNull($id);
        $this->assertSame(1, DB::table('usage_records')->count());

        $row = DB::table('usage_records')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('project-portfolio', $row->source);
        $this->assertSame($this->userId, $row->user_id);
        $this->assertNull($row->conversation_id);
        $this->assertNull($row->agent_id);
        $this->assertNull($row->task_budget_id);
        $this->assertNull($row->co_member_tags);
        $this->assertSame($runId, $row->run_id);
        $this->assertSame($this->server->id, $row->server_id);
        $this->assertSame('Stand-in Server', $row->server_name);
        $this->assertSame('anthropic', $row->provider_type);
        $this->assertSame('claude-sonnet-5', $row->model);
        $this->assertSame(120, (int) $row->input_tokens);
        $this->assertSame(30, (int) $row->output_tokens);
        $this->assertNotNull($row->attempt_group_id);
        $this->assertTrue(Str::isUuid($row->attempt_group_id));
        $this->assertNotSame($id, $row->attempt_group_id);
        $this->assertNotNull($row->total_cost);
        $this->assertFalse((bool) $row->cost_unpriced);

        $second = $this->record(runId: $runId);
        $this->assertNotNull($second);
        $secondRow = DB::table('usage_records')->where('id', $second)->first();
        $this->assertNotSame($row->attempt_group_id, $secondRow->attempt_group_id);

        $usageRows = DB::table('usage_summaries')->get();
        $this->assertCount(1, $usageRows);
        $this->assertSame(UsageSummary::ENTITY_USER, $usageRows[0]->entity_type);
        $this->assertSame($this->userId, $usageRows[0]->entity_id);
        $this->assertSame(2, (int) $usageRows[0]->request_count);
        $this->assertSame(240, (int) $usageRows[0]->input_tokens);
        $this->assertSame(60, (int) $usageRows[0]->output_tokens);

        $costRows = DB::table('cost_summaries')->get();
        $this->assertCount(1, $costRows);
        $this->assertSame(CostSummary::ENTITY_USER, $costRows[0]->entity_type);
        $this->assertSame($this->userId, $costRows[0]->entity_id);
        $this->assertSame($this->userId, $costRows[0]->user_id);
        $this->assertSame('2026-12-08', (string) $costRows[0]->period_date);
        $this->assertSame(2, (int) $costRows[0]->request_count);
        $this->assertSame(
            0,
            bccomp(
                (string) $costRows[0]->priced_cost_total,
                bcadd((string) $row->total_cost, (string) $secondRow->total_cost, 10),
                10
            )
        );

        $this->assertSame(0, DB::table('usage_summaries')->where('entity_type', UsageSummary::ENTITY_CONVERSATION)->count());
        $this->assertSame(0, DB::table('cost_summaries')->where('entity_type', CostSummary::ENTITY_CONVERSATION)->count());
        $this->assertSame(0, DB::table('cost_summaries')->where('entity_type', CostSummary::ENTITY_AGENT)->count());
        $this->assertSame(
            0,
            DB::table('cost_summaries')->where('entity_id', CostSummary::UNATTRIBUTED_AGENT_BUCKET)->count()
        );
    }

    #[Test]
    public function a_reservation_held_by_other_work_in_the_same_gate_stays_held(): void
    {
        $this->priceTheModel();

        app(SpendingCeilingService::class)->upsert(
            BudgetScope::UserDefault,
            SpendingCeiling::INSTALLATION_SCOPE_ID,
            ['amount' => '1000.00', 'period_type' => 'month', 'enforcement_mode' => 'stop'],
        );

        $conversation = Conversation::create([
            'server_id' => $this->server->id,
            'title' => 'Other work',
            'model' => 'claude-sonnet-5',
            'character' => 'Clarion',
            'user_id' => $this->userId,
            'is_processing' => false,
        ]);

        app(BudgetGate::class)->admit($this->userId, BudgetWorkKind::Interactive, $conversation->id);

        $reservation = CostReservation::query()->where('status', CostReservation::STATUS_HELD)->first();
        $this->assertNotNull($reservation, 'the earlier admission must hold a reservation for this test to mean anything');

        $id = $this->record();

        $this->assertNotNull($id);
        $reservation->refresh();
        $this->assertSame(CostReservation::STATUS_HELD, $reservation->status);
        $this->assertNull($reservation->actual_amount);
        $this->assertNull($reservation->resolved_at);
    }
}
