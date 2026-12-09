<?php

namespace Tests\RealDatabase;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\CostSummary;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * Q-R4, FR-024(d): source records and conversation records written for one
 * user at the same instant, from separate operating system processes, on a
 * real MariaDB.
 *
 * Twenty processes each write one source record for U through
 * MetricsRecorder::recordSourceUsage() (the only writer of a source record),
 * and one process writes one conversation record for U through
 * MetricsRecorder::recordUsage(). All twenty-one are held at a marker-file
 * barrier and released together, so they contend for the same user rows of
 * usage_summaries and cost_summaries.
 *
 * Afterwards: 21 usage records; the user usage summary counts 21 requests and
 * the exact token sums; the user cost summary is one row whose cost is the
 * exact sum of 21 units; the conversation rows count only the one
 * conversation record; and the only agent row is the conversation record's
 * own (the unattributed bucket, 1 request) — no source record reaches an
 * agent or conversation row.
 *
 * Run under the engine's own isolation and under the weaker regime with
 * snapshot isolation off (see BudgetConcurrencyTest for why both).
 */
#[Group('real-db')]
class OneShotSummaryConcurrencyTest extends RealDatabaseTestCase
{
    /** Processes writing a source record. */
    private const SOURCE_WORKERS = 20;

    /** Total processes: the source writers plus one conversation writer. */
    private const WORKERS = self::SOURCE_WORKERS + 1;

    /** Cost of one recorded request (one fresh input token at the rate below). */
    private const UNIT_COST = '0.1234567890';

    /** 21 x UNIT_COST, stated rather than computed. */
    private const EXPECTED_TOTAL = '2.5925925690';

    private const PROMPT_TOKENS = 1;
    private const COMPLETION_TOKENS = 2;

    private const PRICED_MODEL = 'one-shot-concurrency-model';
    private const SOURCE = 'project-portfolio';

    protected array $seedTables = [
        'cost_summaries',
        'usage_records',
        'usage_summaries',
        'model_prices',
        'spending_ceilings',
        'agent_runs',
        'agent_run_steps',
        'agent_run_actions',
        'llm_servers',
    ];

    private ?string $scratch = null;

    /** @var array<int, string> */
    private array $workerStderr = [];

    protected function tearDown(): void
    {
        $this->removeScratch();

        parent::tearDown();
    }

    #[Test]
    public function twenty_source_records_and_one_conversation_record_sum_exactly_under_the_engines_own_isolation(): void
    {
        $this->assertConcurrentWritesSumExactly(weakenIsolation: false);
    }

    #[Test]
    public function twenty_source_records_and_one_conversation_record_sum_exactly_with_snapshot_isolation_off(): void
    {
        $this->assertConcurrentWritesSumExactly(weakenIsolation: true);
    }

    private function assertConcurrentWritesSumExactly(bool $weakenIsolation): void
    {
        $this->assertReady();

        $userId = (string) Str::uuid();
        $conversationId = (string) Str::uuid();

        $this->declarePrice();

        $server = Server::create([
            'name' => 'Concurrency Stand-in Server',
            'server_url' => 'http://127.0.0.1:9',
            'provider_type' => ProviderType::Anthropic->value,
        ]);

        $results = $this->runWorkers(
            self::WORKERS,
            $this->workerBody($userId, $conversationId, (string) $server->id, $weakenIsolation),
        );

        $sourceIds = [];
        $conversationWriters = 0;

        foreach ($results as $index => $result) {
            $this->assertSame(
                '',
                trim($this->workerStderr[$index]),
                "Worker {$index} logged a failure while recording: ".$this->workerStderr[$index]
            );

            if ($result['kind'] === 'source') {
                $this->assertIsString(
                    $result['id'] ?? null,
                    "Source worker {$index} got no usage record id: ".json_encode($result)
                );
                $sourceIds[] = $result['id'];
            } else {
                $this->assertSame('conversation', $result['kind']);
                $conversationWriters++;
            }
        }

        $this->assertSame(1, $conversationWriters, 'fixture sanity: exactly one conversation writer');
        $this->assertCount(self::SOURCE_WORKERS, $sourceIds);
        $this->assertCount(self::SOURCE_WORKERS, array_unique($sourceIds), 'every source record has its own id');

        // --- usage_records -------------------------------------------------

        $this->assertSame(
            self::WORKERS,
            DB::table('usage_records')->where('user_id', $userId)->count(),
            '21 usage records: 20 source records and 1 conversation record'
        );

        $sourceRows = DB::table('usage_records')->where('user_id', $userId)->whereNotNull('source')->get();
        $this->assertCount(self::SOURCE_WORKERS, $sourceRows);
        foreach ($sourceRows as $row) {
            $this->assertSame(self::SOURCE, $row->source);
            $this->assertNull($row->conversation_id, 'a source record has no conversation');
            $this->assertSame((string) $server->id, (string) $row->server_id);
            $this->assertContains((string) $row->id, $sourceIds, 'every source row is one a worker was told it wrote');
        }

        $conversationRows = DB::table('usage_records')->where('user_id', $userId)->whereNull('source')->get();
        $this->assertCount(1, $conversationRows);
        $this->assertSame($conversationId, (string) $conversationRows[0]->conversation_id);

        // --- usage_summaries -----------------------------------------------

        $userUsage = DB::table('usage_summaries')
            ->where('entity_type', 'user')
            ->where('entity_id', $userId)
            ->get();
        $this->assertCount(1, $userUsage, 'one user usage summary row, not one per writer');
        $this->assertSame(self::WORKERS, (int) $userUsage[0]->request_count, 'every request counted once against the user');
        $this->assertSame(self::WORKERS * self::PROMPT_TOKENS, (int) $userUsage[0]->input_tokens);
        $this->assertSame(self::WORKERS * self::COMPLETION_TOKENS, (int) $userUsage[0]->output_tokens);
        $this->assertSame(
            self::WORKERS * (self::PROMPT_TOKENS + self::COMPLETION_TOKENS),
            (int) $userUsage[0]->total_tokens
        );

        $conversationUsage = DB::table('usage_summaries')->where('entity_type', 'conversation')->get();
        $this->assertCount(1, $conversationUsage, 'source records create no conversation usage summary row');
        $this->assertSame($conversationId, (string) $conversationUsage[0]->entity_id);
        $this->assertSame(1, (int) $conversationUsage[0]->request_count, 'the conversation row counts only the conversation record');

        // --- cost_summaries ------------------------------------------------

        $userCost = DB::table('cost_summaries')
            ->where('entity_type', CostSummary::ENTITY_USER)
            ->where('entity_id', $userId)
            ->get();
        $this->assertCount(1, $userCost, 'one user cost bucket for the day');
        $this->assertSame(self::WORKERS, (int) $userCost[0]->request_count);
        $this->assertSame(
            0,
            bccomp((string) $userCost[0]->priced_cost_total, self::EXPECTED_TOTAL, 10),
            'the user cost is the exact sum of 21 units, got '.$userCost[0]->priced_cost_total
        );
        $this->assertSame(0, (int) $userCost[0]->unpriced_request_count, 'fixture sanity: every request was priced');

        $conversationCost = DB::table('cost_summaries')->where('entity_type', CostSummary::ENTITY_CONVERSATION)->get();
        $this->assertCount(1, $conversationCost, 'source records create no conversation cost row');
        $this->assertSame($conversationId, (string) $conversationCost[0]->entity_id);
        $this->assertSame(1, (int) $conversationCost[0]->request_count);
        $this->assertSame(0, bccomp((string) $conversationCost[0]->priced_cost_total, self::UNIT_COST, 10));

        $agentCost = DB::table('cost_summaries')->where('entity_type', CostSummary::ENTITY_AGENT)->get();
        $this->assertCount(1, $agentCost, 'the only agent row is the conversation record\'s own');
        $this->assertSame(CostSummary::UNATTRIBUTED_AGENT_BUCKET, (string) $agentCost[0]->entity_id);
        $this->assertSame(1, (int) $agentCost[0]->request_count, 'no source record reaches an agent row');
        $this->assertSame(0, bccomp((string) $agentCost[0]->priced_cost_total, self::UNIT_COST, 10));

        $this->assertSame(
            3,
            DB::table('cost_summaries')->count(),
            'exactly three cost rows exist: user, conversation and unattributed agent'
        );
    }

    // ---------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------

    /** One fresh input token costs exactly UNIT_COST; output is free. */
    private function declarePrice(): void
    {
        DB::table('model_prices')->insert([
            'id' => (string) Str::uuid(),
            'provider_type' => ProviderType::Anthropic->value,
            'model' => self::PRICED_MODEL,
            'reused_input_rate' => '0.00000000',
            'fresh_input_rate' => '123456.78900000',
            'output_rate' => '0.00000000',
            'effective_from' => now()->subDay(),
            'effective_until' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ---------------------------------------------------------------
    // Worker body
    // ---------------------------------------------------------------

    /**
     * Worker index 0 writes the conversation record through recordUsage();
     * every other worker writes one source record through
     * recordSourceUsage(). Each loads the stored server itself, as the
     * one-shot path does.
     */
    private function workerBody(string $userId, string $conversationId, string $serverId, bool $weakenIsolation): string
    {
        $model = self::PRICED_MODEL;
        $providerType = ProviderType::Anthropic->value;
        $source = self::SOURCE;
        $prompt = self::PROMPT_TOKENS;
        $completion = self::COMPLETION_TOKENS;
        $total = $prompt + $completion;

        $weaken = $weakenIsolation ? <<<'PHP'
        try {
            \Illuminate\Support\Facades\DB::statement('SET SESSION innodb_snapshot_isolation = OFF');
        } catch (\Throwable $e) {
            // An engine without the variable is already in the weaker regime.
        }
        PHP : '';

        return <<<PHP
        \$index = (int) (\$argv[1] ?? 0);
        \$usage = ['prompt_tokens' => {$prompt}, 'completion_tokens' => {$completion}, 'total_tokens' => {$total}];

        {$weaken}

        \$recorder = \$app->make(\\ClarionApp\\LlmClient\\Services\\MetricsRecorder::class);

        if (\$index === 0) {
            clarion_barrier();

            \$recorder->recordUsage(
                conversationId: '{$conversationId}',
                userId: '{$userId}',
                attemptGroupId: (string) \\Illuminate\\Support\\Str::uuid(),
                providerUsage: \$usage,
                inputText: 'x',
                outputText: '',
                model: '{$model}',
                providerType: '{$providerType}',
            );

            clarion_emit(['kind' => 'conversation']);
        } else {
            \$server = \\ClarionApp\\LlmClient\\Models\\Server::findOrFail('{$serverId}');

            clarion_barrier();

            \$id = \$recorder->recordSourceUsage(
                userId: '{$userId}',
                source: '{$source}',
                server: \$server,
                model: '{$model}',
                runId: null,
                providerUsage: \$usage,
                inputText: 'x',
                outputText: '',
            );

            clarion_emit(['kind' => 'source', 'id' => \$id]);
        }
        PHP;
    }

    // ---------------------------------------------------------------
    // Process orchestration
    // ---------------------------------------------------------------

    /**
     * Start $count worker processes, hold them all at the barrier, run
     * $betweenPhases if given, release them, and collect what each printed.
     *
     * The barrier is what makes "simultaneous" a fact rather than an
     * aspiration: every worker has booted, connected, and reached the line
     * under test before any of them is allowed past it, so the contention is
     * over the database operation itself and not over PHP startup time.
     *
     * @param  callable|null  $betweenPhases  run once, after every worker has
     *   reached the barrier and before any is released
     * @return array<int, array<string, mixed>>
     */
    private function runWorkers(int $count, string $body, ?callable $betweenPhases = null): array
    {
        $scratch = $this->scratchDir();
        $script = $scratch.'/worker.php';

        file_put_contents($script, $this->workerScript($body, $scratch));

        /** @var array<int, Process> $processes */
        $processes = [];

        for ($i = 0; $i < $count; $i++) {
            $process = new Process([PHP_BINARY, $script, (string) $i], dirname(__DIR__, 2));
            $process->setTimeout(120);
            $process->start();
            $processes[$i] = $process;
        }

        $this->awaitBarrier($scratch, $count, $processes);

        if ($betweenPhases !== null) {
            $betweenPhases();
        }

        // One file releases all of them at once.
        file_put_contents($scratch.'/go', '1');

        $results = [];
        $this->workerStderr = [];

        foreach ($processes as $index => $process) {
            $process->wait();

            $this->workerStderr[$index] = $process->getErrorOutput();

            $this->assertTrue(
                $process->isSuccessful(),
                "Worker {$index} failed (exit {$process->getExitCode()}): "
                .$process->getErrorOutput().$process->getOutput()
            );

            $decoded = json_decode(trim($process->getOutput()), true);

            $this->assertIsArray(
                $decoded,
                "Worker {$index} produced no result payload. Output: ".$process->getOutput()
                .' Errors: '.$process->getErrorOutput()
            );

            $results[$index] = $decoded;
        }

        return $results;
    }

    /**
     * Block until every worker has announced that it is ready, failing with
     * the workers' own diagnostics rather than a bare timeout if they have
     * not.
     *
     * @param  array<int, Process>  $processes
     */
    private function awaitBarrier(string $scratch, int $count, array $processes): void
    {
        $deadline = microtime(true) + 60;

        while (microtime(true) < $deadline) {
            if (count(glob($scratch.'/ready-*')) >= $count) {
                return;
            }

            foreach ($processes as $index => $process) {
                if (!$process->isRunning() && !$process->isSuccessful()) {
                    $this->fail(
                        "Worker {$index} died before reaching the barrier: "
                        .$process->getErrorOutput().$process->getOutput()
                    );
                }
            }

            usleep(20_000);
        }

        $reached = count(glob($scratch.'/ready-*'));

        // Release whatever is waiting so nothing is left hanging, then say
        // what was actually observed.
        file_put_contents($scratch.'/go', '1');

        $this->fail("Only {$reached} of {$count} workers reached the barrier within the timeout");
    }

    /**
     * The worker program: a minimal application pointed at the same
     * provisioned database this test class is using, plus the body under
     * test.
     *
     * Deliberately not booted. Booting would run the package provider's
     * scheduling and route registration, none of which a worker needs; the
     * two things Eloquent actually requires — a connection resolver and an
     * event dispatcher — are wired directly instead.
     */
    private function workerScript(string $body, string $scratch): string
    {
        $spec = $this->getSpec();
        $root = realpath(__DIR__.'/../../');
        $connection = var_export($spec->toConnectionConfig(), true);
        $appKey = base64_encode(random_bytes(32));

        return <<<PHP
        <?php

        require_once '{$root}/vendor/autoload.php';

        /** Announce readiness, then wait to be released with everybody else. */
        function clarion_barrier(): void
        {
            file_put_contents('{$scratch}/ready-'.getmypid(), '1');

            \$deadline = microtime(true) + 60;

            while (!file_exists('{$scratch}/go')) {
                if (microtime(true) > \$deadline) {
                    fwrite(STDERR, "barrier timeout\\n");
                    exit(1);
                }

                usleep(5000);
            }
        }

        function clarion_emit(array \$payload): void
        {
            echo json_encode(\$payload);
        }

        \$app = new Illuminate\\Foundation\\Application('{$root}/vendor');

        // Facades are wired by a bootstrapper this worker never runs, and
        // the code under test reaches for Log and DB through them.
        Illuminate\\Support\\Facades\\Facade::setFacadeApplication(\$app);

        \$app->singleton('config', fn () => new Illuminate\\Config\\Repository([]));

        \$app->singleton('multichain', function () {
            return new class {
                public function __call(\$m, \$a) { return null; }
                public function publish(\$s, \$k, \$v) { return 'stub'; }
                public function liststreams(\$s) { throw new \\Exception('not found'); }
                public function create(\$t, \$n, \$p) { return null; }
                public function subscribe(\$s) { return null; }
            };
        });

        \$config = \$app['config'];
        \$config->set('app.key', 'base64:{$appKey}');
        \$config->set('app.timezone', 'UTC');
        \$config->set('database.default', 'mysql');
        \$config->set('database.connections.mysql', {$connection});
        \$config->set('cache.default', 'array');
        \$config->set('cache.stores.array', ['driver' => 'array']);
        // Logged to stderr rather than discarded: several of the code paths
        // under test swallow their own failures and log them, and a worker
        // that quietly did nothing would otherwise read as a worker that
        // found nothing to do.
        \$config->set('logging.default', 'stderr');
        \$config->set('logging.channels.stderr', [
            'driver' => 'monolog',
            'handler' => Monolog\\Handler\\StreamHandler::class,
            'with' => ['stream' => 'php://stderr'],
        ]);
        \$config->set('eloquent-multichain-bridge.disabled', true);

        \$app->register(Illuminate\\Database\\DatabaseServiceProvider::class);
        \$app->register(Illuminate\\Cache\\CacheServiceProvider::class);
        \$app->register(\\ClarionApp\\LlmClient\\LlmClientServiceProvider::class);

        Illuminate\\Database\\Eloquent\\Model::setConnectionResolver(\$app['db']);
        Illuminate\\Database\\Eloquent\\Model::setEventDispatcher(\$app['events']);

        // ShouldBroadcastNow events resolve a broadcast factory before any
        // listener runs. There is nothing to broadcast to from a worker, and
        // a binding failure here would be swallowed by the notifier's own
        // catch and read as "no crossing happened".
        \$app->singleton(Illuminate\\Contracts\\Broadcasting\\Factory::class, function () {
            return new class implements Illuminate\\Contracts\\Broadcasting\\Factory {
                public function connection(\$name = null) { return \$this; }
                public function queue(\$event) { }
                public function event(\$event = null) { }
            };
        });

        try {
        {$body}
        } catch (\\Throwable \$e) {
            fwrite(STDERR, get_class(\$e).': '.\$e->getMessage()."\\n".\$e->getTraceAsString()."\\n");
            exit(1);
        }
        PHP;
    }

    private function scratchDir(): string
    {
        if ($this->scratch === null) {
            $this->scratch = sys_get_temp_dir().'/one_shot_summary_concurrency_'.uniqid();
            mkdir($this->scratch, 0700, true);
        }

        return $this->scratch;
    }

    private function removeScratch(): void
    {
        if ($this->scratch === null || !is_dir($this->scratch)) {
            $this->scratch = null;

            return;
        }

        foreach (glob($this->scratch.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->scratch);

        $this->scratch = null;
    }
}
