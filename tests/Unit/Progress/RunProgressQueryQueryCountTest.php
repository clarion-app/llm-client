<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Services\RunProgressQuery;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SeedsRunProgress;
use Tests\TestCase;

/**
 * The cost of the progress view does not grow with the run, and each state
 * costs exactly what it is budgeted over the number of queries the view issued
 * before liveness was added:
 *
 *   waiting_on_user      +1  (which kind of wait: question, stopped, ceiling, confirmation)
 *   running_tool         +2  (the delegation behind the call, that helper's liveness)
 *   waiting_on_helpers   +2  (the batch's start, the helpers' liveness)
 *   waiting_for_model    +0  (the open step's start rides on the existing step query)
 *   every other state    +0
 */
class RunProgressQueryQueryCountTest extends TestCase
{
    use SeedsRunProgress;

    /** Queries forRun() issued per scenario before liveness existed (measured on the spec 134 code). */
    private const BASELINE = [
        'waiting_on_user' => 7,
        'running_tool' => 7,
        'waiting_on_helpers' => 8,
        'waiting_for_model' => 7,
        'between_steps' => 7,
        'interrupted' => 7,
        'finished' => 4,
    ];

    /** What liveness may add per scenario. */
    private const EXTRA = [
        'waiting_on_user' => 1,
        'running_tool' => 2,
        'waiting_on_helpers' => 2,
        'waiting_for_model' => 0,
        'between_steps' => 0,
        'interrupted' => 0,
        'finished' => 0,
    ];

    private string $userId = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-12 10:30:41.120000', 'UTC'));
        config(['llm-client.run_trace.enabled' => true]);
    }

    protected function tearDown(): void
    {
        $this->clearProgressTables();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** Steps 1..$steps completed, then the scenario's own open step. */
    private function build(string $scenario, int $steps): string
    {
        $overrides = match ($scenario) {
            'interrupted' => ['resume_state' => 'interrupted', 'interrupted_at' => $this->stamp('2026-10-12 10:29:00')],
            'finished' => ['end_state' => 'completed', 'resume_state' => null, 'ended_at' => $this->stamp('2026-10-12 10:30:00')],
            default => [],
        };
        $runId = $this->seedRun($this->userId, $overrides);
        for ($position = 1; $position <= $steps; $position++) {
            $this->seedStep($runId, $position, 'completed', 'committed');
        }
        $next = $steps + 1;

        switch ($scenario) {
            case 'waiting_on_user':
                $this->seedQuestion($runId, $this->userId, 'pending');
                break;
            case 'running_tool':
                $call = $this->checkpointCall('started', 'run_command') + ['started_at' => '2026-10-12T10:02:11.120000Z'];
                $this->seedStep($runId, $next, 'in_progress', 'model_recorded', ['call_tool' => $call]);
                $helper = $this->seedRun($this->userId, ['last_progress_at' => $this->stamp('2026-10-12 10:29:50')]);
                $this->seedDelegation($runId, $this->userId, 'in_progress', (string) Str::uuid(), [
                    'batch_id' => null,
                    'parent_tool_call_id' => 'call_tool',
                    'helper_run_id' => $helper,
                ]);
                break;
            case 'waiting_on_helpers':
                $this->seedStep($runId, $next, 'in_progress', 'model_recorded', ['call_a' => $this->checkpointCall('started', 'delegate_to_helper', 'delegate_to_helper')]);
                $batch = (string) Str::uuid();
                foreach ([1, 2, 3] as $n) {
                    $helper = $this->seedRun($this->userId, ['last_progress_at' => $this->stamp('2026-10-12 10:29:50')]);
                    $this->seedDelegation($runId, $this->userId, $n === 1 ? 'completed' : 'in_progress', $batch, ['helper_run_id' => $helper]);
                }
                break;
            case 'waiting_for_model':
                $this->seedStep($runId, $next, 'in_progress', 'open');
                break;
            default:
                break;
        }

        return $runId;
    }

    private function queryCount(string $runId): int
    {
        $run = AgentRun::findOrFail($runId);
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count) {
            $count++;
        });
        app(RunProgressQuery::class)->forRun($run);

        return $count;
    }

    /** @return array<string, array{0: string}> */
    public static function scenarios(): array
    {
        return array_map(fn (string $name) => [$name], array_combine(array_keys(self::BASELINE), array_keys(self::BASELINE)));
    }

    #[Test]
    #[DataProvider('scenarios')]
    public function the_view_costs_the_same_for_a_short_and_a_long_run_and_exactly_its_budget(string $scenario): void
    {
        $short = $this->queryCount($this->build($scenario, 5));
        $long = $this->queryCount($this->build($scenario, 150));

        $this->assertSame($short, $long, "{$scenario}: the query count does not depend on the size of the run");
        $this->assertSame(
            self::BASELINE[$scenario] + self::EXTRA[$scenario],
            $short,
            "{$scenario}: baseline ".self::BASELINE[$scenario].' plus the liveness budget of '.self::EXTRA[$scenario],
        );
    }
}
