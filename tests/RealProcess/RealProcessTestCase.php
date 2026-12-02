<?php

namespace Tests\RealProcess;

use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\AgentHelperService;
use ClarionApp\LlmClient\Services\AgentService;
use ClarionApp\LlmClient\Services\RoleAssignmentService;
use ClarionApp\LlmClient\ValueObjects\ModelRole;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\GeneratorConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use Tests\RealDatabase\RealDatabaseTestCase;
use Tests\RealProcess\Support\LiveApplication;
use Tests\RealProcess\Support\LiveClient;
use Tests\RealProcess\Support\LiveInstallation;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\LiveTokenFactory;
use Tests\RealProcess\Support\OutcomeRecorder;
use Tests\RealProcess\Support\StandInModel;
use Tests\RealProcess\Support\StandInTelegram;
use Tests\RealProcess\Support\TelegramSource;

/**
 * Base class of the live situations (group `real-process`; every subclass
 * carries the group attribute itself).
 *
 * It builds on the real-database harness: the throwaway MariaDB, its isolation
 * guard and its migrations (the only migrate there is). After that it seeds
 * the live fixtures, writes the configuration every live process reads and
 * starts the stand-ins. The processes of the installation are started by the
 * situation, through `$this->live`.
 *
 * Situations never call a service, handler or job class directly. They read
 * the database for assertions and polling, and drive everything else through
 * real processes and real HTTP.
 */
abstract class RealProcessTestCase extends RealDatabaseTestCase
{
    /** Situations known to the harness itself: class => [situation id, check ids]. */
    private const KNOWN_SITUATIONS = [
        HarnessSelfTest::class => ['S0', ['harness']],
    ];

    protected ?LiveInstallation $live = null;
    protected ?StandInModel $model = null;
    protected ?StandInTelegram $telegram = null;
    protected ?OutcomeRecorder $recorder = null;

    /** @var list<array{id: string, token: string, name: string, root_agent_id: string, root_agent_version_id: string, helper_ids: list<string>}> */
    protected array $users = [];
    protected string $serverId = '';

    private ?string $scratch = null;
    private ?int $webPort = null;
    /** @var array<string, string> */
    private array $canaryValues = [];
    private float $startedAt = 0.0;
    private ?string $situationId = null;
    /** @var list<string> */
    private array $checkIds = [];
    private bool $liveReady = false;

    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);

        // The Telegram tables must exist on the throwaway database, and the
        // harness's own migrate (before any live process starts) is the only
        // way they get there.
        $telegram = TelegramSource::resolve();
        if ($telegram !== null) {
            TelegramSource::register($telegram);
            $providers[] = TelegramSource::PROVIDER;
        }

        return $providers;
    }

    // ------------------------------------------------------------------
    // Situation bookkeeping
    // ------------------------------------------------------------------

    /** Name this situation and the checks it proves, for the outcome file. @param list<string> $checks */
    protected function situation(string $id, array $checks): void
    {
        $this->situationId = $id;
        $this->checkIds = $checks;
    }

    /** @return array<string, string> kind => value, never to be written anywhere */
    protected function canaries(): array
    {
        return $this->canaryValues;
    }

    protected function telegramSource(): ?string
    {
        return TelegramSource::resolve();
    }

    protected function liveTiming(): string
    {
        return getenv('LIVE_VERIFY_TIMING') === 'production' ? 'production' : 'fast';
    }

    // ------------------------------------------------------------------
    // Set up
    // ------------------------------------------------------------------

    protected function setUp(): void
    {
        $this->startedAt = microtime(true);
        $this->scaffold();
        $this->checkPrerequisites();

        parent::setUp();

        if ($this->skippedClass || !$this->migrated) {
            return;
        }

        $this->createHostTables();
        $this->emptyEveryTable();
        $this->startModelStandIn();
        $this->seedFixtures();
        $this->writeLiveConfig();
        $this->startStandIns();
        $this->liveReady = true;
    }

    /** The parts that do not need the database: scratch directory, ports, canaries, recorder. */
    private function scaffold(): void
    {
        if ($this->live !== null) {
            return;
        }

        $this->scratch = sys_get_temp_dir() . '/live_verify_' . bin2hex(random_bytes(5));
        mkdir($this->scratch, 0700, true);
        $this->webPort = StandInModel::freePort();

        $this->canaryValues = [
            'model' => 'LIVE-CANARY-MODEL-' . bin2hex(random_bytes(6)),
            'bot' => random_int(100000000, 999999999) . ':LIVE-CANARY-BOT-' . bin2hex(random_bytes(6)),
        ];

        $this->live = new LiveInstallation(
            $this->scratch,
            $this->scratch . '/live-config.json',
            ['ledger_path' => $this->scratch . '/ledger.log'],
            $this->webPort,
        );
        $this->recorder = new OutcomeRecorder($this->live, $this->canaryValues, $this->liveTiming(), dirname(__DIR__, 1) . '/RealProcess/outcomes');
    }

    private function checkPrerequisites(): void
    {
        $missing = [];
        foreach (['posix', 'pcntl'] as $extension) {
            if (!extension_loaded($extension)) {
                $missing[] = "the {$extension} extension";
            }
        }
        if (!function_exists('proc_open')) {
            $missing[] = 'proc_open';
        }
        if (!is_executable('/usr/bin/setsid') && !is_executable('/bin/setsid')) {
            $missing[] = 'setsid';
        }

        if ($missing === []) {
            return;
        }

        $reason = 'Live verification needs ' . implode(', ', $missing);
        $this->skippedClass = true;
        $strict = getenv('LLM_CLIENT_REAL_DB_STRICT');
        if ($strict === '1' || $strict === 'true') {
            $this->fail("Strict mode: {$reason}");
        }
        $this->markTestSkipped($reason);
    }

    private function createHostTables(): void
    {
        // The host application owns these; the package's migrations do not create them.
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }
        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        if (!Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }
        if (!Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }
    }

    /** Each test starts from empty tables; the harness migrated once for the class. */
    private function emptyEveryTable(): void
    {
        $tables = DB::select(
            "SELECT TABLE_NAME AS name FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
        );
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            if ($table->name !== 'migrations') {
                DB::table($table->name)->truncate();
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function seedFixtures(): void
    {
        $this->app['config']->set('llm-client.run_trace.enabled', true);

        // The catalogue the agents are defined against: the two ledger operations.
        $document = LiveApplication::ledgerDocument();
        (new \ReflectionClass(\ClarionApp\Backend\ApiManager::class))->getProperty('apiDocsCache')->setValue(null, $document);
        $this->app->instance(Generator::class, new class($document) extends Generator {
            public function __construct(private array $document)
            {
            }

            public function __invoke(?GeneratorConfig $config = null): array
            {
                return $this->document;
            }
        });

        foreach ([
            ['ledger.write', 'POST', '/ledger/write', 'Write to the ledger (effectful)'],
            ['ledger.read', 'GET', '/ledger/read', 'Read from the ledger (effect-free)'],
        ] as [$operationId, $method, $path, $summary]) {
            $row = [
                'operation_id' => $operationId,
                'package_name' => '@clarion-app/ledger',
                'summary' => $summary,
                'method' => $method,
                'path' => $path,
                'searchable_text' => "{$operationId} {$summary} ledger",
                'param_schema' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('operation_search_index', 'type')) {
                $row['type'] = 'operation';
            }
            DB::table('operation_search_index')->insert($row);
        }

        $server = Server::create([
            'id' => (string) Str::uuid(),
            'name' => 'Live model stand-in',
            'provider_type' => 'openai',
            // The stand-in is started before the fixtures; its address is fixed for the test.
            'server_url' => $this->earlyModel->baseUrl(),
            'token' => $this->canaryValues['model'],
        ]);
        $this->serverId = $server->id;

        $agents = app(AgentService::class);
        $this->users = [];
        foreach (['a', 'b', 'c'] as $letter) {
            $user = \ClarionApp\Backend\Models\User::create([
                'id' => (string) Str::uuid(),
                'name' => "Live User {$letter}",
                'email' => "live-{$letter}@example.test",
                'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
            ]);
            app(RoleAssignmentService::class)->set(ModelRole::Inference, $user->id, $server->id, 'live-model');

            $root = $agents->create($user->id, "name: live-root-{$letter}\ninstructions: You carry out the live task.");
            $helperIds = [];
            foreach ([1, 2, 3] as $n) {
                $helper = $agents->create($user->id, "name: live-helper-{$letter}{$n}\ninstructions: You do one part of the live task.");
                app(AgentHelperService::class)->assign($user->id, $root->id, $helper->id);
                $helperIds[] = $helper->id;
            }

            $this->users[] = [
                'id' => $user->id,
                'token' => 'live-token-' . bin2hex(random_bytes(8)),
                'name' => $user->name,
                'root_agent_id' => $root->id,
                'root_agent_version_id' => $root->current_version_id,
                'helper_ids' => $helperIds,
            ];
        }
    }

    private ?StandInModel $earlyModel = null;

    /** The model stand-in starts before the fixtures, because the Server row names its address. */
    private function startModelStandIn(): void
    {
        $this->earlyModel = new StandInModel($this->scratch, $this->canaryValues['model']);
        $this->earlyModel->start(LiveScenario::new()->helperAnswersAtOnce()->otherwise());
    }

    private function writeLiveConfig(): void
    {
        $spec = $this->getSpec();
        $fast = $this->liveTiming() === 'fast';

        $config = [
            'connection' => $spec->toConnectionConfig(),
            'app_key' => $this->app['config']->get('app.key'),
            'expected_database' => $spec->database,
            'timing' => $this->liveTiming(),
            'web_url' => $this->live->webUrl(),
            'model_url' => $this->earlyModel->url(),
            'telegram_url' => null,
            'telegram_src' => TelegramSource::resolve(),
            'canaries' => $this->canaryValues,
            'ledger_path' => $this->scratch . '/ledger.log',
            'ledger_seconds' => $fast ? 4 : 20,
            'live_tokens' => array_column($this->users, 'id', 'token'),
            'cadence_seconds' => $fast ? 5 : 60,
            'config' => $fast ? [
                'llm-client.resume.detection_window_seconds' => 10,
                'llm-client.resume.consensus_finish_lease_seconds' => 10,
                'llm-client.resume.helper_lease_seconds' => 10,
                'llm-client.resume.lease_grace_seconds' => 0,
                'llm-client.progress.liveness_interval_seconds' => 2,
                'llm-client.progress.silence_threshold_seconds' => 6,
                'llm-client.agent_questions.min_expiry_minutes' => 1,
                'llm-client.task_budget.prompt_wait_minutes' => 1,
            ] : [],
        ];

        $this->telegram = null;
        if ($config['telegram_src'] !== null) {
            $this->telegram = (new StandInTelegram($this->scratch))->start();
            $config['telegram_url'] = $this->telegram->baseUrl();
            $this->telegram->sendWebhooksTo($this->live->webUrl() . '/api/clarion-app/telegram-integration/webhook/' . $this->users[0]['id']);
        }

        file_put_contents($this->scratch . '/live-config.json', json_encode($config, JSON_THROW_ON_ERROR));
        file_put_contents($this->scratch . '/ledger.log', '');
        $this->live->useConfig($config, (float) $config['cadence_seconds']);
    }

    private function startStandIns(): void
    {
        $this->model = $this->earlyModel;
        $this->recorder->addLog('model', $this->model->logPath());
        $this->recorder->addLog('model server', $this->scratch . '/model/server.log');
        if ($this->telegram !== null) {
            $this->recorder->addLog('telegram', $this->telegram->logPath());
            $this->recorder->addLog('telegram server', $this->telegram->serverLogPath());
        }
    }

    // ------------------------------------------------------------------
    // Helpers for situations
    // ------------------------------------------------------------------

    protected function clientFor(int $userIndex = 0): LiveClient
    {
        return new LiveClient($this->live->webUrl(), $this->users[$userIndex]['token']);
    }

    protected function makeConversation(int $userIndex = 0, string $title = 'Live task'): Conversation
    {
        $user = $this->users[$userIndex];

        return Conversation::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user['id'],
            'server_id' => $this->serverId,
            'model' => 'live-model',
            'title' => $title,
            'character' => 'Assistant',
            'agent_id' => $user['root_agent_id'],
            'agent_version_id' => $user['root_agent_version_id'],
        ]);
    }

    // ------------------------------------------------------------------
    // Tear down
    // ------------------------------------------------------------------

    protected function tearDown(): void
    {
        $failure = null;

        try {
            $failure = $this->finishSituation();
        } finally {
            $this->stopEverything();
            parent::tearDown();
        }

        if ($failure !== null) {
            throw new AssertionFailedError($failure);
        }
    }

    /** Record the outcome and run the canary scan. Returns a failure message when the scan failed a passing test. */
    private function finishSituation(): ?string
    {
        if ($this->recorder === null) {
            // Skipped before setUp() ran: still recorded.
            $this->startedAt = microtime(true);
            $this->scaffold();
        }

        $status = $this->status();
        [$id, $checks] = $this->situationFor();
        $endedAt = microtime(true);
        $scanFailure = null;

        if ($this->liveReady && !$status->isSkipped()) {
            $findings = array_merge($this->recorder->scanCanaries(), $this->recorder->scanClamped());
            if ($findings !== []) {
                $scanFailure = implode('; ', array_unique($findings));
            }
        }

        if ($this->skippedClass || $status->isSkipped() || $status->isIncomplete()) {
            $this->recorder->record($id, $checks, OutcomeRecorder::COULD_NOT_BE_EXERCISED, $this->startedAt, $endedAt, null, $status->message());
        } elseif ($status->isFailure() || $status->isError() || $scanFailure !== null) {
            $message = $status->isSuccess() ? (string) $scanFailure : $status->message();
            $this->recorder->record($id, $checks, 'failed', $this->startedAt, $endedAt, $message);
        } else {
            $this->recorder->record($id, $checks, 'passed', $this->startedAt, $endedAt);
        }

        return $status->isSuccess() ? $scanFailure : null;
    }

    /** @return array{0: string, 1: list<string>} */
    private function situationFor(): array
    {
        if ($this->situationId !== null) {
            return [$this->situationId, $this->checkIds];
        }

        return self::KNOWN_SITUATIONS[static::class] ?? [static::class . '::' . $this->name(), []];
    }

    private function stopEverything(): void
    {
        try {
            $this->live?->stopAll();
            $this->earlyModel?->stop();
            $this->telegram?->stop();
        } finally {
            if ($this->scratch !== null && getenv('LIVE_VERIFY_KEEP') !== '1') {
                $this->removeScratch($this->scratch);
            }
            $this->live = null;
            $this->model = null;
            $this->earlyModel = null;
            $this->telegram = null;
            $this->recorder = null;
            $this->scratch = null;
            $this->liveReady = false;
            $this->situationId = null;
            $this->checkIds = [];
        }
    }

    private function removeScratch(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
