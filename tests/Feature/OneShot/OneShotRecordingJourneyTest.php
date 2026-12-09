<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Every answered one-shot request leaves exactly one usage record, marked as
 * system work for the named user and source, tied to the request's own run
 * and to no conversation, agent or task. When that record cannot be written
 * the request is not an answer.
 */
class OneShotRecordingJourneyTest extends TestCase
{
    use OneShotJourney;

    private const GENERIC_SENTENCE = 'The model request could not be completed.';

    private const WRITE_FAILURE_MESSAGE = 'usage-write-refused-7f3c91 at /secret/path';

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
    public function an_answered_request_writes_exactly_one_system_work_record(): void
    {
        $recordsBefore = UsageRecord::query()->pluck('id')->all();
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $newRecords = UsageRecord::query()->whereNotIn('id', $recordsBefore)->get();
        $this->assertCount(1, $newRecords, 'exactly one usage record was written for the request');

        $this->assertTrue(
            $result->succeeded(),
            'the request was answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('A tidy summary.', $result->text);

        $record = $newRecords->first();
        $this->assertNotNull($result->usageRecordId, 'the answer names its usage record');
        $this->assertSame((string) $record->id, (string) $result->usageRecordId);

        $this->assertSame((string) $this->journeyUser->id, (string) $record->user_id);
        $this->assertNotNull($record->source, 'the record carries the system-work mark');
        $this->assertSame(self::ONE_SHOT_SOURCE, $record->source);
        $this->assertSame((string) $this->namedServer->id, (string) $record->server_id);
        $this->assertSame($this->namedServer->name, $record->server_name);
        $this->assertSame(self::ONE_SHOT_MODEL, $record->model);
        $this->assertSame(120, (int) $record->input_tokens);
        $this->assertSame(30, (int) $record->output_tokens);
        $this->assertNull($record->conversation_id);
        $this->assertNull($record->agent_id);
        $this->assertNull($record->task_budget_id);

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $run = $newRuns->first();
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame(self::ONE_SHOT_SOURCE, $run->source);
        $this->assertSame(RunEndState::Completed, $run->end_state);
        $this->assertNotNull($record->run_id);
        $this->assertSame((string) $run->id, (string) $record->run_id);

        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function the_record_belongs_to_the_named_user_not_the_signed_in_one(): void
    {
        $signedIn = $this->makeUser('Signed In V');
        $this->actingAs($signedIn);

        $recordsBefore = UsageRecord::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $newRecords = UsageRecord::query()->whereNotIn('id', $recordsBefore)->get();
        $this->assertCount(1, $newRecords, 'exactly one usage record was written for the request');

        $this->assertTrue(
            $result->succeeded(),
            'the request was answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );

        $record = $newRecords->first();
        $this->assertSame((string) $result->usageRecordId, (string) $record->id);
        $this->assertSame((string) $this->journeyUser->id, (string) $record->user_id);
        $this->assertNotSame((string) $signedIn->id, (string) $record->user_id);
        $this->assertSame(
            0,
            UsageRecord::query()->where('user_id', (string) $signedIn->id)->count(),
            'nothing was recorded for the signed-in user',
        );
    }

    #[Test]
    public function an_answer_whose_record_cannot_be_written_is_a_failure(): void
    {
        $recordsBefore = UsageRecord::query()->count();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$warnings): void {
            if ($logged->level === 'warning') {
                $warnings[] = $logged->message.' '.json_encode($logged->context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        });

        $armed = true;
        UsageRecord::creating(function () use (&$armed): void {
            if ($armed) {
                throw new \RuntimeException(self::WRITE_FAILURE_MESSAGE);
            }
        });

        try {
            $result = $this->oneShot()->ask($this->request());
        } finally {
            $armed = false;
        }

        $this->assertCount(1, $this->namedStandIn->requests(), 'S was asked and answered');

        $this->assertFalse($result->succeeded(), 'an unrecorded answer was returned as a success');
        $this->assertSame(OneShotFailureKind::Failed, $result->failureKind);
        $this->assertSame(self::GENERIC_SENTENCE, $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);

        $this->assertSame($recordsBefore, UsageRecord::query()->count(), 'a usage record was written');
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $run = $newRuns->first();
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame((string) $this->journeyUser->id, (string) $run->user_id);
        $this->assertSame(RunEndState::Failed, $run->end_state);

        $this->assertNotEmpty($warnings, 'the lost write was logged as a warning');
        foreach ($warnings as $warning) {
            $this->assertStringNotContainsString('usage-write-refused-7f3c91', $warning);
            $this->assertStringNotContainsString('/secret/path', $warning);
        }

        $this->assertDecoyUntouched();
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
