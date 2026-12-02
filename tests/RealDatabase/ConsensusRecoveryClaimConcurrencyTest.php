<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * A multi-opinion request whose finisher died is handed to exactly one
 * recovery, on the engine production runs, with real competing connections.
 *
 * The fast suite proves the hand-over on one SQLite connection, which
 * serialises every statement itself. Only real processes, each with its own
 * connection, can show that the compare-and-set which mints a recovery lets
 * exactly one of several simultaneous sweeps through. Eight processes are
 * released together at a barrier and run the real sweep command; then two
 * processes each take one job off the real database queue and run it.
 *
 * Each sweep records whether it found the request's lease lapsed at the
 * instant it started (the same predicate the sweep selects on). A round in
 * which fewer than two sweeps did is inconclusive, because the race never
 * happened, and is repeated, up to five times.
 */
#[Group('real-db')]
class ConsensusRecoveryClaimConcurrencyTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['consensus_requests', 'agent_delegations', 'messages', 'conversations'];

    private const QUESTION = 'What is the answer?';

    private const ANSWER = 'The answer is 42.';

    private const SWEEPS = 8;

    private const MAX_ROUNDS = 5;

    /** Scratch directory holding this test's barrier files and worker scripts. */
    private ?string $scratch = null;

    /** @var array<int, string> */
    private array $workerStderr = [];

    private bool $createdJobsTable = false;

    protected function tearDown(): void
    {
        $this->removeScratch();
        if ($this->createdJobsTable && Schema::hasTable('jobs')) {
            Schema::drop('jobs');
        }

        parent::tearDown();
    }

    #[Test]
    public function eight_concurrent_sweeps_hand_a_stalled_request_to_exactly_one_recovery(): void
    {
        $this->assertReady();
        $this->ensureJobsTable();

        $conclusive = 0;
        $sweepsThatSelected = [];

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            DB::table('jobs')->delete();
            DB::table('messages')->delete();
            DB::table('agent_delegations')->delete();
            DB::table('consensus_requests')->delete();
            DB::table('conversations')->delete();
            [$requestId, $conversationId] = $this->seedStalledRequest();

            $sweeps = $this->runWorkers(self::SWEEPS, $this->sweepWorkerBody($requestId));
            $selected = count(array_filter($sweeps, fn (array $r) => $r['selected']));
            $sweepsThatSelected[$round] = $selected;
            foreach ($sweeps as $index => $result) {
                $this->assertSame('', trim($this->workerStderr[$index]), "Round {$round}, sweep {$index} logged: ".$this->workerStderr[$index]);
            }

            if ($selected < 2) {
                continue; // The race did not happen; try again.
            }
            $conclusive++;

            $queued = DB::table('jobs')->where('payload', 'like', '%ResumeConsensusRequestJob%')->count();
            $this->assertSame(1, $queued, "Round {$round}: {$selected} sweeps found the request stalled; exactly one recovery job is queued");
            $this->assertSame(1, (int) DB::table('consensus_requests')->where('id', $requestId)->value('finish_attempts'), "Round {$round}: the recovery is counted once");

            $workers = $this->runWorkers(2, $this->queueWorkerBody());
            foreach ($workers as $index => $result) {
                $this->assertSame('', trim($this->workerStderr[$index]), "Round {$round}, worker {$index} logged: ".$this->workerStderr[$index]);
            }
            $this->assertSame(1, count(array_filter($workers, fn (array $r) => $r['ran'])), "Round {$round}: exactly one worker proceeds with the recovery");
            $this->assertSame(1, DB::table('messages')->where('conversation_id', $conversationId)->where('role', 'assistant')->where('content', self::ANSWER)->count(), "Round {$round}: one answer message");
            $this->assertNotNull(DB::table('consensus_requests')->where('id', $requestId)->value('completed_at'), "Round {$round}: the request ended");

            break;
        }

        $this->assertGreaterThanOrEqual(1, $conclusive, 'no round had two sweeps find the request stalled at once; sweeps that did, by round: '.json_encode($sweepsThatSelected));
    }

    // ---------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------

    private function ensureJobsTable(): void
    {
        if (Schema::hasTable('jobs')) {
            return;
        }
        Schema::create('jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $this->createdJobsTable = true;
    }

    /**
     * A single-contributor request whose contributor finished, whose
     * finisher is gone and whose lease lapsed a few seconds ago.
     *
     * @return array{0: string, 1: string} request id, conversation id
     */
    private function seedStalledRequest(): array
    {
        $conversationId = (string) Str::uuid();
        $helperConversationId = (string) Str::uuid();
        $userId = (string) Str::uuid();
        $requestId = (string) Str::uuid();
        $now = now();

        DB::table('conversations')->insert([
            'id' => $conversationId, 'user_id' => $userId, 'model' => 'gpt-4', 'character' => 'assistant',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('consensus_requests')->insert([
            'id' => $requestId,
            'conversation_id' => $conversationId,
            'owner_user_id' => $userId,
            'coordinator_agent_id' => null,
            'question' => self::QUESTION,
            'dispatched_count' => 1,
            'status' => 'single_contributor_fallback',
            'started_at' => $now->copy()->subSeconds(1000)->format('Y-m-d H:i:s.u'),
            'finish_holder' => (string) Str::uuid(),
            'finish_lease_expires_at' => $now->copy()->subSeconds(5)->format('Y-m-d H:i:s.u'),
            'finish_attempts' => 0,
        ]);
        DB::table('agent_delegations')->insert([
            'id' => (string) Str::uuid(),
            'parent_conversation_id' => $conversationId,
            'helper_agent_id' => (string) Str::uuid(),
            'helper_conversation_id' => $helperConversationId,
            'owner_user_id' => $userId,
            'task' => self::QUESTION,
            'depth' => 1,
            'status' => 'completed',
            'origin' => 'delegate_to_helper',
            'result_status' => 'success',
            'result_summary' => self::ANSWER,
            'started_at' => $now->copy()->subSeconds(990)->format('Y-m-d H:i:s.u'),
            'completed_at' => $now->copy()->subSeconds(900)->format('Y-m-d H:i:s.u'),
        ]);

        return [$requestId, $conversationId];
    }

    // ---------------------------------------------------------------
    // Worker bodies
    // ---------------------------------------------------------------

    /** The real sweep command, started at the barrier; reports whether it found the request's lease lapsed as it began. */
    private function sweepWorkerBody(string $requestId): string
    {
        return <<<PHP
        \$command = \$app->make(\ClarionApp\LlmClient\Commands\ResumeInterruptedRunsCommand::class);
        \$command->setLaravel(\$app);

        clarion_barrier();

        \$selected = Illuminate\Support\Facades\DB::table('consensus_requests')
            ->where('id', '{$requestId}')
            ->whereIn('status', ['in_progress', 'single_contributor_fallback'])
            ->whereNull('completed_at')
            ->where('finish_lease_expires_at', '<', now()->format('Y-m-d H:i:s.u'))
            ->exists();

        \$output = new Symfony\Component\Console\Output\BufferedOutput();
        \$code = \$command->run(new Symfony\Component\Console\Input\ArrayInput([]), \$output);
        clarion_emit(['selected' => \$selected, 'code' => \$code, 'output' => \$output->fetch()]);
        PHP;
    }

    /** One worker takes one job off the real database queue and runs it, as `queue:work --once` does. */
    private function queueWorkerBody(): string
    {
        return <<<'PHP'
        clarion_barrier();

        $job = $app['queue']->connection('database')->pop('default');
        if ($job === null) {
            clarion_emit(['ran' => false]);
        } else {
            $job->fire();
            clarion_emit(['ran' => true]);
        }
        PHP;
    }

    // ---------------------------------------------------------------
    // Process orchestration (the other claim-concurrency tests', unchanged)
    // ---------------------------------------------------------------

    private function runWorkers(int $count, string $body): array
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

        // A fresh scratch directory (and worker script) is used per call.
        $this->removeScratch();
        $this->scratch = null;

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
     * two things Eloquent actually requires -- a connection resolver and an
     * event dispatcher -- are wired directly instead.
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

        // The multichain bridge's model listener uses the framework's Str alias, which a booted application registers.
        class_alias(Illuminate\\Support\\Str::class, 'Str');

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
        // the code under test reaches for DB through it.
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
        // Logged to stderr rather than discarded: a worker that quietly did
        // nothing would otherwise be indistinguishable from one that found
        // nothing to do.
        \$config->set('logging.default', 'stderr');
        \$config->set('logging.channels.stderr', [
            'driver' => 'monolog',
            'handler' => Monolog\\Handler\\StreamHandler::class,
            'with' => ['stream' => 'php://stderr'],
        ]);
        \$config->set('eloquent-multichain-bridge.disabled', true);
        // A claim announces the run's changed state to its owner's screen.
        // The worker has no broadcaster to announce to, and what it tests is
        // the claim itself, so the run record's announcements are off.
        \$config->set('llm-client.run_trace.enabled', false);

        \$config->set('queue.default', 'database');
        \$config->set('queue.connections.database', ['driver' => 'database', 'connection' => 'mysql', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 86400, 'after_commit' => false]);
        \$config->set('queue.failed', ['driver' => 'null']);
        \$config->set('broadcasting.default', 'null');

        \$app->register(Illuminate\\Database\\DatabaseServiceProvider::class);
        \$app->register(Illuminate\\Bus\\BusServiceProvider::class);
        \$app->register(Illuminate\\Queue\\QueueServiceProvider::class);
        \$app->register(Illuminate\\Broadcasting\\BroadcastServiceProvider::class);
        \$app->register(Illuminate\\Cache\\CacheServiceProvider::class);
        \$app->register(\\ClarionApp\\LlmClient\\LlmClientServiceProvider::class);

        Illuminate\\Database\\Eloquent\\Model::setConnectionResolver(\$app['db']);
        Illuminate\\Database\\Eloquent\\Model::setEventDispatcher(\$app['events']);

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
            $this->scratch = sys_get_temp_dir().'/consensus_recovery_claim_'.uniqid();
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
