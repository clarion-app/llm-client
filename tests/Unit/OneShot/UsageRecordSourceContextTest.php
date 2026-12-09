<?php

namespace Tests\Unit\OneShot;

use ClarionApp\LlmClient\Models\UsageRecord;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A usage record written for a one-shot request (source set) never takes
 * the run or task left in the ambient Context by whatever dispatched the
 * work; a conversation record (no source) still does.
 */
class UsageRecordSourceContextTest extends TestCase
{
    private string $ambientRunId;

    private string $ambientTaskBudgetId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ambientRunId = (string) Str::uuid();
        $this->ambientTaskBudgetId = (string) Str::uuid();

        Context::add('run_id', $this->ambientRunId);
        Context::add('task_budget_id', $this->ambientTaskBudgetId);
    }

    protected function tearDown(): void
    {
        Context::forget('run_id');
        Context::forget('task_budget_id');
        DB::table('usage_records')->delete();

        parent::tearDown();
    }

    private function attributes(array $overrides = []): array
    {
        return array_merge([
            'conversation_id' => (string) Str::uuid(),
            'user_id' => (string) Str::uuid(),
            'attempt_group_id' => (string) Str::uuid(),
            'input_tokens' => 10,
            'output_tokens' => 5,
            'total_tokens' => 15,
            'model' => 'stand-in-model',
            'provider_type' => 'openai',
        ], $overrides);
    }

    private function stored(UsageRecord $record): object
    {
        return DB::table('usage_records')->where('id', $record->id)->first();
    }

    public function test_source_record_with_null_run_and_task_keeps_both_null(): void
    {
        $record = UsageRecord::create($this->attributes([
            'source' => 'project-portfolio.summary',
            'task_budget_id' => null,
        ]));

        $this->assertNull($record->run_id);
        $this->assertNull($record->task_budget_id);

        $row = $this->stored($record);
        $this->assertNull($row->run_id);
        $this->assertNull($row->task_budget_id);
    }

    public function test_source_record_keeps_its_own_run_and_never_takes_the_ambient_task(): void
    {
        $ownRunId = (string) Str::uuid();

        $record = new UsageRecord($this->attributes([
            'source' => 'project-portfolio.summary',
        ]));
        $record->run_id = $ownRunId;
        $record->save();

        $row = $this->stored($record);
        $this->assertSame($ownRunId, $row->run_id);
        $this->assertNull($row->task_budget_id);
    }

    public function test_source_record_keeps_an_explicit_task_budget_id_as_given(): void
    {
        $givenTaskBudgetId = (string) Str::uuid();

        $record = UsageRecord::create($this->attributes([
            'source' => 'project-portfolio.summary',
            'task_budget_id' => $givenTaskBudgetId,
        ]));

        $row = $this->stored($record);
        $this->assertSame($givenTaskBudgetId, $row->task_budget_id);
        $this->assertNull($row->run_id);
    }

    public function test_writing_a_source_record_leaves_the_ambient_context_untouched(): void
    {
        UsageRecord::create($this->attributes([
            'source' => 'project-portfolio.summary',
        ]));

        $this->assertSame($this->ambientRunId, Context::get('run_id'));
        $this->assertSame($this->ambientTaskBudgetId, Context::get('task_budget_id'));
    }

    public function test_record_without_source_still_takes_ambient_run_and_task(): void
    {
        $record = UsageRecord::create($this->attributes());

        $row = $this->stored($record);
        $this->assertSame($this->ambientRunId, $row->run_id);
        $this->assertSame($this->ambientTaskBudgetId, $row->task_budget_id);
    }

    public function test_record_without_source_keeps_explicit_run_and_task(): void
    {
        $ownRunId = (string) Str::uuid();
        $ownTaskBudgetId = (string) Str::uuid();

        $record = new UsageRecord($this->attributes([
            'task_budget_id' => $ownTaskBudgetId,
        ]));
        $record->run_id = $ownRunId;
        $record->save();

        $row = $this->stored($record);
        $this->assertSame($ownRunId, $row->run_id);
        $this->assertSame($ownTaskBudgetId, $row->task_budget_id);
    }
}
