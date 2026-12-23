<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Jobs\AgentStreamStepJob;
use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Jobs\ResumeInterruptedRunJob;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Integration\Harness\InterruptedRunJourneys;
use Tests\Support\SavedRunStateJourneys;

/**
 * Four tasks as a Laravel 11 node stored them between runs (paused on a
 * web question, interrupted with its lease lapsed, stopped by its user, and
 * in progress with a Telegram status message due an update), inserted as
 * stored, read and acted on exactly as the same four states made now:
 *
 * - the progress view of each run;
 * - each run's resume events, listed in order;
 * - the resume sweep claims the interrupted run once, and not the stopped one;
 * - the progress sweep picks up the run whose status message is due;
 * - answering the question is accepted and queues the continuation once.
 *
 * The same four states are first made now, by the same journeys that made
 * the stored ones, and give the expected results; the tables are then
 * emptied and the stored rows inserted under the clock they were captured
 * at, so lease, expiry and interval checks keep their relation to now.
 */
class SavedRunStateReadbackTest extends AssembledSystemTestCase
{
    use InterruptedRunJourneys;
    use RefreshDatabase;
    use SavedRunStateJourneys;

    /** The four tasks, in the order they are observed. */
    private const STATES = ['paused_on_web_question', 'interrupted', 'stopped', 'status_message_mid_run'];

    /** @var array<string, mixed>|null */
    private static ?array $storedState = null;

    /** @return array<string, mixed> */
    private static function storedState(): array
    {
        return self::$storedState ??= json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/upgrade/saved-run-state.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /** The package's migrations, with no wrapping transaction: a worker's run lease refuses to be written inside one. */
    protected function refreshTestDatabase(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // The key the stored rows' encrypted server token was made with.
        $app['config']->set('app.key', json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/upgrade/encrypted-values.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )['app_key']);
    }

    protected function tearDown(): void
    {
        // The agent loop's journeys leave a handler each behind.
        restore_error_handler();
        restore_exception_handler();
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function stored_run_state_is_read_and_acted_on_like_state_made_now(): void
    {
        $fixture = self::storedState();

        $native = $this->buildSavedRunState($fixture['started_at']);
        $this->assertSame($fixture['capture_instant'], $native['capture_instant'], 'precondition: the states made now are complete at the stored capture instant');
        $expected = $this->observe($native);

        $this->emptyEveryTable();
        Carbon::setTestNow(Carbon::parse($fixture['capture_instant'], $fixture['capture_instant_timezone']));
        $this->insertStoredRows();
        // Embeddings come from the conversations' server, as they did for the states made now.
        config(['llm-client.memory.embedding.server_id' => $fixture['tables']['llm_servers'][0]['id']]);
        $stored = $this->observe($fixture);

        $this->assertSame($expected, $stored);

        // What that is, on the stored rows.
        $this->assertSame('waiting_on_user', $stored['progress']['paused_on_web_question']['state']);
        $this->assertSame('question', $stored['progress']['paused_on_web_question']['waiting_on']);
        $this->assertSame('cancelled', $stored['progress']['stopped']['state'], 'the stopped run reads as cancelled');
        $this->assertSame('user_stopped', $stored['progress']['stopped']['end_detail']);
        $this->assertSame('stopped_early', AgentRun::findOrFail($fixture['runs']['stopped'])->end_state->value, 'the stopped run is stored as stopped early');
        $this->assertSame(
            array_column($this->storedEvents($fixture['runs']['interrupted']), 'kind'),
            array_column($stored['resume_events']['interrupted']['data'], 'kind'),
            'the interrupted run\'s events are listed in the order they were stored',
        );
        $this->assertSame(['interruption_detected', 'resume_started'], array_column($stored['resume_events']['interrupted']['data'], 'kind'));
        $this->assertSame(['interruption_detected', 'resume_started', 'resume_refused_cancelled'], array_column($stored['resume_events']['stopped']['data'], 'kind'));
        $this->assertSame(['interrupted'], $stored['resume_sweep']['resumed'], 'the sweep claims the interrupted run once, and not the stopped one');
        $this->assertSame(['status_message_mid_run'], $stored['progress_sweep']['pushed'], 'the progress sweep picks up the due status message');
        $this->assertSame(201, $stored['answer']['status'], 'the answer is accepted');
        $this->assertSame('answered', $stored['answer']['body']['status']);
        $this->assertSame(1, $stored['answer']['continuations'], 'the continuation is queued once');
        $this->assertSame(['paused_on_web_question'], $stored['answer']['continued'], 'it continues the paused run');
    }

    /**
     * Read and act on the four tasks, in a fixed order, and return what was
     * seen with every id named by the role it plays.
     *
     * @param array{runs: array<string, string>, conversations: array<string, string>, question_id: string, user_id: string} $ids
     * @return array<string, mixed>
     */
    private function observe(array $ids): array
    {
        $names = [$ids['question_id'] => 'question', $ids['user_id'] => 'user'];
        foreach ($ids['runs'] as $state => $id) {
            $names[$id] = "run:{$state}";
        }
        foreach ($ids['conversations'] as $state => $id) {
            $names[$id] = "conversation:{$state}";
        }
        $user = User::findOrFail($ids['user_id']);
        $seen = [];

        foreach (self::STATES as $state) {
            $seen['progress'][$state] = app(RunProgressQuery::class)->forRun(AgentRun::findOrFail($ids['runs'][$state]));
        }

        foreach (self::STATES as $state) {
            $response = $this->actingAs($user, 'api')->getJson("/api/clarion-app/llm-client/agent-runs/{$ids['runs'][$state]}/resume-events");
            $seen['resume_events'][$state] = ['status' => $response->status()] + $response->json();
        }

        $this->fakeTheQueues();
        $seen['resume_sweep']['exit'] = Artisan::call('llm-client:resume-interrupted-runs');
        $seen['resume_sweep']['resumed'] = $this->namesOf(Queue::pushed(ResumeInterruptedRunJob::class)->map(fn ($job) => $job->runId)->all(), $names);

        $this->fakeTheQueues();
        $seen['progress_sweep']['exit'] = Artisan::call('llm-client:emit-run-progress');
        $seen['progress_sweep']['pushed'] = $this->namesOf(Queue::pushed(EmitRunProgressJob::class)->map(fn ($job) => $job->runId)->all(), $names);

        $this->fakeTheQueues();
        $response = $this->actingAs($user, 'api')->postJson("/api/clarion-app/llm-client/question/{$ids['question_id']}/answer", ['selected' => [1]]);
        $streamed = Queue::pushed(AgentStreamStepJob::class)->map(fn ($job) => (string) ($job->data['run_id'] ?? ''))->all();
        $seen['answer'] = [
            'status' => $response->status(),
            'body' => $response->json(),
            'continuations' => count($streamed) + Queue::pushed(ResumeInterruptedRunJob::class)->count(),
            'continued' => $this->namesOf($streamed, $names),
        ];

        return $this->named($seen, $names);
    }

    private function fakeTheQueues(): void
    {
        Queue::fake([AgentStreamStepJob::class, ResumeInterruptedRunJob::class, EmitRunProgressJob::class]);
    }

    /**
     * @param list<string> $ids
     * @param array<string, string> $names
     * @return list<string>
     */
    private function namesOf(array $ids, array $names): array
    {
        $listed = array_map(fn (string $id) => isset($names[$id]) ? substr($names[$id], strlen('run:')) : $id, array_values($ids));
        sort($listed);

        return $listed;
    }

    /**
     * Every id replaced by the role it plays, or by "<id>" when it names a
     * row made along the way (an event, a step, a message).
     *
     * @param array<string, string> $names
     */
    private function named(mixed $value, array $names): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->named($item, $names), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        $value = strtr($value, $names);

        return preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '<id>', $value);
    }

    private function emptyEveryTable(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');
        foreach (Schema::getTables() as $table) {
            if ($table['name'] !== 'migrations' && !str_starts_with($table['name'], 'sqlite_')) {
                DB::table($table['name'])->delete();
            }
        }
        DB::statement('PRAGMA foreign_keys = ON');
        Cache::flush();
        $this->assertSame(0, DB::table('agent_runs')->count(), 'precondition: no run is left from the states made now');
    }

    /** The stored rows exactly as the fixture holds them, parents first. */
    private function insertStoredRows(): void
    {
        $fixture = self::storedState();
        foreach ($fixture['insert_order'] as $table) {
            foreach ($fixture['tables'][$table] as $row) {
                DB::table($table)->insert($row);
            }
        }
    }

    /** @return list<array<string, mixed>> the stored resume events of a run, in the fixture's order */
    private function storedEvents(string $runId): array
    {
        return array_values(array_filter(self::storedState()['tables']['agent_run_resume_events'], fn (array $row) => $row['run_id'] === $runId));
    }
}
