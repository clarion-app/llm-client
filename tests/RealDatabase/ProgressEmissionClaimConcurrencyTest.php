<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * Task-wide emission limits on the engine production runs, with real
 * competing processes.
 *
 * The fast suite proves the emission claim by running a second job from
 * inside the first's adapter call. Only the real engine, with real
 * connections racing, shows that the conditional UPDATE that claims a task's
 * status row lets exactly one worker through. Real operating-system
 * processes, each with its own connection and its own copy of the emission
 * job, are released together at a barrier (RunLeaseClaimConcurrencyTest's
 * pattern). Their channel adapter appends one line per call to a file shared
 * by all of them, and pauses briefly inside each call so a second worker
 * really does arrive while the first is still talking to the channel.
 *
 *  - several workers handle the same task at once: one send, and the row says
 *    one message sent;
 *  - the clock is moved on past the edit interval (the row's own timestamps
 *    are what the limits compare, so they are moved back) and the workers
 *    race again: one edit;
 *  - fifty rounds, each with its own task: no round ever breaks a limit.
 */
#[Group('real-db')]
class ProgressEmissionClaimConcurrencyTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['agent_run_status_messages', 'agent_run_steps', 'agent_runs', 'conversations'];

    private const WORKERS = 4;

    private const ROUNDS = 50;

    /** Scratch directory holding this test's barrier files, adapter log and worker scripts. */
    private ?string $scratch = null;

    /** @var array<int, string> */
    private array $workerStderr = [];

    /**
     * Directory of the adapter log. Apart from the scratch directory, which is
     * emptied after every race (a fresh one per call): the log must outlive
     * the race it records, to be read once the workers have finished.
     */
    private ?string $logDir = null;

    protected function tearDown(): void
    {
        $this->removeScratch();
        if ($this->logDir !== null) {
            foreach (glob($this->logDir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->logDir);
            $this->logDir = null;
        }

        parent::tearDown();
    }

    #[Test]
    public function workers_racing_one_task_send_one_status_message_and_then_make_one_edit(): void
    {
        $this->assertReady();

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            [$runId] = $this->seedTask();

            // A first status message is due: several workers race for it.
            $this->raceWorkers($runId);
            $this->assertSame(['send'], $this->adapterCalls(), "Round {$round}: exactly one send");
            $row = DB::table('agent_run_status_messages')->where('run_id', $runId)->first();
            $this->assertNotNull($row, "Round {$round}: the status row exists");
            $this->assertSame(1, (int) $row->messages_sent, "Round {$round}: the row says one message was sent");
            $this->assertNotNull($row->message_ref, "Round {$round}: the message is recorded");
            $this->assertNull($row->claim_token, "Round {$round}: the claim is released");

            // A minute later, with the task having moved on: one edit.
            $this->clearAdapterLog();
            DB::table('agent_run_status_messages')->where('run_id', $runId)->update([
                'last_emitted_at' => now()->subSeconds(61)->format('Y-m-d H:i:s.u'),
            ]);
            $this->completeAStep($runId);
            $this->raceWorkers($runId);
            $this->assertSame(['edit'], $this->adapterCalls(), "Round {$round}: exactly one edit");
            $row = DB::table('agent_run_status_messages')->where('run_id', $runId)->first();
            $this->assertSame(1, (int) $row->messages_sent, "Round {$round}: still one message");
            $this->assertSame(1, (int) $row->edits, "Round {$round}: the row says one edit");
            $this->assertNull($row->claim_token, "Round {$round}: the claim is released");

            // Raced again with nothing due: nothing.
            $this->clearAdapterLog();
            $this->raceWorkers($runId);
            $this->assertSame([], $this->adapterCalls(), "Round {$round}: nothing is due, nothing is sent");
        }
    }

    // ---------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------

    /** A task in a messaging conversation, five minutes in, working. @return array{0: string, 1: string} run id, conversation id */
    private function seedTask(): array
    {
        $userId = (string) Str::uuid();
        $conversationId = (string) Str::uuid();
        DB::table('conversations')->insert([
            'id' => $conversationId, 'user_id' => $userId, 'model' => 'test-model', 'character' => 'Clarion',
            'channel' => 'telegram', 'is_processing' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $runId = (string) Str::uuid();
        DB::table('agent_runs')->insert([
            'id' => $runId, 'kind' => 'interactive', 'user_id' => $userId, 'conversation_id' => $conversationId,
            'started_at' => now()->subMinutes(5)->format('Y-m-d H:i:s.u'), 'end_state' => 'in_progress',
            'resume_mode' => 'sync', 'resume_driver' => 'root', 'resume_state' => 'working',
            'dispatch_id' => (string) Str::uuid(), 'consecutive_interruptions' => 0,
        ]);

        return [$runId, $conversationId];
    }

    private function completeAStep(string $runId): void
    {
        $at = now()->format('Y-m-d H:i:s.u');
        DB::table('agent_run_steps')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $runId, 'position' => 1 + (int) DB::table('agent_run_steps')->where('run_id', $runId)->count(),
            'started_at' => $at, 'ended_at' => $at, 'end_state' => 'completed', 'checkpoint_state' => 'committed',
        ]);
    }

    /** @return list<string> the kinds of the calls the workers made to the channel, in order */
    private function adapterCalls(): array
    {
        $file = $this->adapterLogPath();

        return is_file($file) ? array_values(array_filter(array_map('trim', file($file)))) : [];
    }

    private function clearAdapterLog(): void
    {
        @unlink($this->adapterLogPath());
    }

    private function adapterLogPath(): string
    {
        if ($this->logDir === null) {
            $this->logDir = sys_get_temp_dir().'/progress_emission_log_'.uniqid();
            mkdir($this->logDir, 0700, true);
        }

        return $this->logDir.'/adapter.log';
    }

    // ---------------------------------------------------------------
    // Worker body
    // ---------------------------------------------------------------

    private function raceWorkers(string $runId): void
    {
        $results = $this->runWorkers(self::WORKERS, $this->emitWorkerBody($runId));

        foreach ($results as $index => $result) {
            $this->assertSame('', trim($this->workerStderr[$index]), "Worker {$index} logged: ".$this->workerStderr[$index]);
        }
    }

    /**
     * The real emission job, handled through the container, with a channel
     * adapter that writes one line per call to the shared log.
     */
    private function emitWorkerBody(string $runId): string
    {
        $log = $this->adapterLogPath();
        $adapter = <<<'ADAPTER'
        class ScratchProgressAdapter implements \ClarionApp\LlmClient\Contracts\ConversationChannelDelivery, \ClarionApp\LlmClient\Contracts\PresentsProgress
        {
            public function __construct(private string $log)
            {
            }

            public function channel(): string
            {
                return 'telegram';
            }

            public function progressCapabilities(): \ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities
            {
                return new \ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities(true, true, 4000);
            }

            public function sendProgress(\ClarionApp\LlmClient\Models\Conversation $conversation, \ClarionApp\LlmClient\ValueObjects\ProgressPresentation $presentation): \ClarionApp\LlmClient\ValueObjects\ProgressDelivery
            {
                $this->record('send');

                return \ClarionApp\LlmClient\ValueObjects\ProgressDelivery::sent('ref-'.getmypid());
            }

            public function editProgress(\ClarionApp\LlmClient\Models\Conversation $conversation, string $messageRef, \ClarionApp\LlmClient\ValueObjects\ProgressPresentation $presentation): \ClarionApp\LlmClient\ValueObjects\ProgressDelivery
            {
                $this->record('edit');

                return \ClarionApp\LlmClient\ValueObjects\ProgressDelivery::edited();
            }

            public function deliver(\ClarionApp\LlmClient\Models\Conversation $conversation, string $text): \ClarionApp\LlmClient\ValueObjects\DeliveryResult
            {
                $this->record('deliver');

                return \ClarionApp\LlmClient\ValueObjects\DeliveryResult::ok();
            }

            private function record(string $kind): void
            {
                file_put_contents($this->log, $kind."\n", FILE_APPEND | LOCK_EX);
                // Stay inside the call long enough for a competing worker to arrive.
                usleep(250000);
            }
        }
        ADAPTER;

        return <<<PHP
        {$adapter}

        \$app->make(\\ClarionApp\\LlmClient\\Services\\ConversationChannelRegistry::class)->register(new ScratchProgressAdapter({$this->quote($log)}));
        \$job = new \\ClarionApp\\LlmClient\\Jobs\\EmitRunProgressJob('{$runId}');

        clarion_barrier();

        \$app->call([\$job, 'handle']);
        clarion_emit(['pid' => getmypid()]);
        PHP;
    }

    private function quote(string $value): string
    {
        return var_export($value, true);
    }

    // ---------------------------------------------------------------
    // Process orchestration (RunLeaseClaimConcurrencyTest's, unchanged)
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
        // The worker has no broadcaster; run announcements are off. The emission
        // under test is driven by the job itself, not by a nudge.
        \$config->set('llm-client.run_trace.enabled', false);

        \$app->register(Illuminate\\Database\\DatabaseServiceProvider::class);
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
            $this->scratch = sys_get_temp_dir().'/progress_emission_concurrency_'.uniqid();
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
