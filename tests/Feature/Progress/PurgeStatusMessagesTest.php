<?php

namespace Tests\Feature\Progress;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A task's status-message row is purged with its run, in the same chunks, and
 * never before it: a row of a retained run stays.
 */
class PurgeStatusMessagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        config(['llm-client.run_trace.enabled' => true, 'llm-client.run_trace.retention_days' => 90]);
    }

    protected function tearDown(): void
    {
        foreach (['agent_run_status_messages', 'agent_run_steps', 'agent_runs'] as $table) {
            DB::table($table)->delete();
        }
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** A closed run (ended `$daysAgo` days ago) with a status row. */
    private function runWithStatusRow(int $daysAgo): string
    {
        $runId = (string) Str::uuid();
        $ended = now()->subDays($daysAgo)->format('Y-m-d H:i:s.u');
        DB::table('agent_runs')->insert([
            'id' => $runId, 'kind' => 'interactive', 'user_id' => (string) Str::uuid(), 'conversation_id' => (string) Str::uuid(),
            'started_at' => now()->subDays($daysAgo)->subHour()->format('Y-m-d H:i:s.u'), 'ended_at' => $ended,
            'end_state' => 'completed', 'step_count' => 0,
        ]);
        DB::table('agent_run_status_messages')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $runId, 'conversation_id' => (string) Str::uuid(),
            'channel' => 'telegram', 'mode' => 'edit', 'message_ref' => '1:2', 'messages_sent' => 1,
            'finalized_at' => $ended, 'created_at' => $ended, 'updated_at' => $ended,
        ]);

        return $runId;
    }

    #[Test]
    public function status_rows_are_purged_with_their_expired_runs_and_rows_of_retained_runs_stay(): void
    {
        $old = $this->runWithStatusRow(120);
        $recent = $this->runWithStatusRow(10);

        $this->assertSame(0, Artisan::call('llm-client:purge-run-traces'));

        $this->assertSame(0, DB::table('agent_runs')->where('id', $old)->count(), 'the expired run is purged');
        $this->assertSame(0, DB::table('agent_run_status_messages')->where('run_id', $old)->count(), 'and so is its status row');
        $this->assertSame(1, DB::table('agent_runs')->where('id', $recent)->count());
        $this->assertSame(1, DB::table('agent_run_status_messages')->where('run_id', $recent)->count(), 'a retained run keeps its row');
    }

    #[Test]
    public function more_runs_than_one_chunk_are_purged_with_all_their_status_rows(): void
    {
        $old = [];
        for ($i = 0; $i < 520; $i++) {
            $old[] = $this->runWithStatusRow(120);
        }

        $this->assertSame(0, Artisan::call('llm-client:purge-run-traces'));

        $this->assertSame(0, DB::table('agent_runs')->count());
        $this->assertSame(0, DB::table('agent_run_status_messages')->count(), 'no status row outlives its run, in any chunk');
    }

    #[Test]
    public function a_dry_run_deletes_nothing(): void
    {
        $this->runWithStatusRow(120);

        $this->assertSame(0, Artisan::call('llm-client:purge-run-traces', ['--dry-run' => true]));

        $this->assertSame(1, DB::table('agent_run_status_messages')->count());
    }
}
