<?php

namespace Tests\Fixtures\upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\LlmClient\Models\Agent;
use ClarionApp\LlmClient\Models\AgentHelperAssignment;
use ClarionApp\LlmClient\Models\AgentShareGrant;
use ClarionApp\LlmClient\Models\AgentVersion;
use ClarionApp\LlmClient\Models\CapabilityOffering;
use ClarionApp\LlmClient\Models\CodingProject;
use ClarionApp\LlmClient\Models\ConversationWorkCeiling;
use ClarionApp\LlmClient\Models\DeclarativeMemory;
use ClarionApp\LlmClient\Models\EpisodicMemory;
use ClarionApp\LlmClient\Models\EvalCase;
use ClarionApp\LlmClient\Models\EvalCaseVersion;
use ClarionApp\LlmClient\Models\EvalSuite;
use ClarionApp\LlmClient\Models\FeedbackExtractionLog;
use ClarionApp\LlmClient\Models\FeedbackOptOut;
use ClarionApp\LlmClient\Models\FeedbackSignal;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\McpClientConnectionTest;
use ClarionApp\LlmClient\Models\McpClientServer;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Models\ModelPrice;
use ClarionApp\LlmClient\Models\RateLimit;
use ClarionApp\LlmClient\Models\ReductionStep;
use ClarionApp\LlmClient\Models\RoleAssignment;
use ClarionApp\LlmClient\Models\SchedulerTrigger;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Models\SpendingCeiling;
use ClarionApp\MultiChain\Facades\MultiChain;
use Tests\Integration\Harness\InterruptedRunJourneys;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\AgentRunResumeEvent;
use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\McpConfirmationToken;
use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Services\McpSessionManager;
use ClarionApp\LlmClient\Services\ResumeEventLog;
use ClarionApp\LlmClient\AgentLoopStreamHandler;
use ClarionApp\LlmClient\HandleOpenAIConversationStreamResponse;
use ClarionApp\LlmClient\Jobs\RunSequenceStageJob;
use ClarionApp\LlmClient\Services\AgentService;
use ClarionApp\LlmClient\Services\ConversationCondenser;
use ClarionApp\LlmClient\Services\MemoryService;
use ClarionApp\LlmClient\Services\RoleResolver;
use ClarionApp\LlmClient\Services\SchemaValidator;
use ClarionApp\LlmClient\Services\ToolResultCondenser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;
use Tests\Integration\AssembledSystemTestCase;
use Tests\Support\SavedRunStateJourneys;

/**
 * Writes the JSON fixtures in this directory, which record what the Laravel 11
 * line of this package generates and stores, so tests can check that a later
 * framework line still reads and treats the same data the same way.
 *
 * This is not a test: the file name does not end in Test.php, so
 * `phpunit tests/` never collects it. Run it by path, on the Laravel 11
 * harness only, and never to make a failing test pass:
 *
 *     vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php
 *
 * Each method writes one file, with sorted keys and pretty printing so that
 * a regenerated file diffs cleanly. Everything runs on the test application's
 * own in-memory SQLite database, built by the package's migrations.
 *
 * Every run writes new random ids into the files it writes, so regenerate one
 * file at a time, with --filter naming its method, and leave the others as
 * committed:
 *
 *     vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php --filter replicated_payloads
 */
class GenerateUpgradeFixtures extends AssembledSystemTestCase
{
    use InterruptedRunJourneys;
    use RefreshDatabase;
    use SavedRunStateJourneys;

    /**
     * The package's migrations, with no wrapping transaction: a worker's run
     * lease refuses to be written inside one.
     */
    protected function refreshTestDatabase(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }

    /** The frozen now() the stored rows' timestamps are made under. */
    private const CAPTURE_INSTANT = '2026-12-22 12:34:56.123456';

    /** How many ids to keep per kind, each made by the model's own newUniqueId(). */
    private const IDS_PER_KIND = 5;

    /** Seconds a confirmation token lives, as McpToolExecutor gives it by default. */
    private const TOKEN_EXPIRY_SECONDS = 300;

    /** The four models whose ids come from the framework's HasUuids generator. */
    private const KINDS = [
        'AgentRunResumeEvent' => AgentRunResumeEvent::class,
        'AgentRunStatusMessage' => AgentRunStatusMessage::class,
        'McpConfirmationToken' => McpConfirmationToken::class,
        'McpSession' => McpSession::class,
    ];

    /**
     * The application key the encrypted values are made with. A fixed key, so
     * a later framework line can be shown to decrypt what this one stored.
     */
    private const APP_KEY = 'base64:bGxtLWNsaWVudC11cGdyYWRlLWZpeHR1cmUta2V5ISE=';

    /** Where the clock starts for the saved run state; it moves on from here. */
    private const RUN_STATE_START = '2026-12-22 12:00:00.123456';

    /** Users the replicated rows point at; they are made with replication off. */
    private const OWNER_ID = '00000158-0000-4000-8000-000000000001';

    private const RECIPIENT_ID = '00000158-0000-4000-8000-000000000002';

    /**
     * The replicated models, parents first, each with the fixed id its row is
     * given. A column naming another fixture row holds that row's id here,
     * even where the row comes later in the list (an agent's current version,
     * an eval case's current version), because no such column has a foreign
     * key in the schema.
     */
    private const REPLICATED = [
        'Server' => ['class' => Server::class, 'id' => '00000158-0000-4000-8000-000000000101'],
        'LanguageModel' => ['class' => LanguageModel::class, 'id' => '00000158-0000-4000-8000-000000000102'],
        'RoleAssignment' => ['class' => RoleAssignment::class, 'id' => '00000158-0000-4000-8000-000000000103'],
        'Agent' => ['class' => Agent::class, 'id' => '00000158-0000-4000-8000-000000000104'],
        'AgentVersion' => ['class' => AgentVersion::class, 'id' => '00000158-0000-4000-8000-000000000105'],
        'AgentHelperAssignment' => ['class' => AgentHelperAssignment::class, 'id' => '00000158-0000-4000-8000-000000000106'],
        'AgentShareGrant' => ['class' => AgentShareGrant::class, 'id' => '00000158-0000-4000-8000-000000000107'],
        'CapabilityOffering' => ['class' => CapabilityOffering::class, 'id' => '00000158-0000-4000-8000-000000000108'],
        'CodingProject' => ['class' => CodingProject::class, 'id' => '00000158-0000-4000-8000-000000000109'],
        'SchedulerTrigger' => ['class' => SchedulerTrigger::class, 'id' => '00000158-0000-4000-8000-000000000110'],
        'Conversation' => ['class' => Conversation::class, 'id' => '00000158-0000-4000-8000-000000000111'],
        'Message' => ['class' => Message::class, 'id' => '00000158-0000-4000-8000-000000000112'],
        'EpisodicMemory' => ['class' => EpisodicMemory::class, 'id' => '00000158-0000-4000-8000-000000000113'],
        'DeclarativeMemory' => ['class' => DeclarativeMemory::class, 'id' => '00000158-0000-4000-8000-000000000114'],
        'FeedbackSignal' => ['class' => FeedbackSignal::class, 'id' => '00000158-0000-4000-8000-000000000115'],
        'FeedbackExtractionLog' => ['class' => FeedbackExtractionLog::class, 'id' => '00000158-0000-4000-8000-000000000116'],
        'FeedbackOptOut' => ['class' => FeedbackOptOut::class, 'id' => '00000158-0000-4000-8000-000000000117'],
        'EvalSuite' => ['class' => EvalSuite::class, 'id' => '00000158-0000-4000-8000-000000000118'],
        'EvalCase' => ['class' => EvalCase::class, 'id' => '00000158-0000-4000-8000-000000000119'],
        'EvalCaseVersion' => ['class' => EvalCaseVersion::class, 'id' => '00000158-0000-4000-8000-000000000120'],
        'McpClientServer' => ['class' => McpClientServer::class, 'id' => '00000158-0000-4000-8000-000000000121'],
        'ModelPrice' => ['class' => ModelPrice::class, 'id' => '00000158-0000-4000-8000-000000000122'],
        'ReductionStep' => ['class' => ReductionStep::class, 'id' => '00000158-0000-4000-8000-000000000123'],
        'RateLimit' => ['class' => RateLimit::class, 'id' => '00000158-0000-4000-8000-000000000124'],
        'SpendingCeiling' => ['class' => SpendingCeiling::class, 'id' => '00000158-0000-4000-8000-000000000125'],
        'ConversationWorkCeiling' => ['class' => ConversationWorkCeiling::class, 'id' => '00000158-0000-4000-8000-000000000126'],
    ];

    /**
     * The plaintext each encrypted column is set to. Each is under 32 bytes,
     * so its stored ciphertext stays within the 255 characters of the
     * string columns that hold the two replicated ones.
     */
    private const SERVER_TOKEN = 'sk-fixture/token-ü-0158';

    private const MCP_SERVER_CREDENTIAL = 'Bearer fixture/cred-é-0158';

    private const CONNECTION_TEST_CREDENTIAL = 'fixture/connection-test-ß-0158';

    /**
     * Classes with a null-defaulting class-typed constructor parameter that
     * the container never builds, so what it would hand them says nothing.
     */
    private const NEVER_CONTAINER_BUILT = [
        HandleOpenAIConversationStreamResponse::class => 'never built by the container: http-queue\'s SendHttpStreamRequest::handle() makes its callback with new ($callback_name)(), so its $metricsRecorder is null there on every framework line (the handler then records no usage itself); tests construct it with new',
    ];

    /** Classes that must be among those resolved, or the scan has gone wrong. */
    private const EXPECTED_RESOLVED = [
        AgentLoopStreamHandler::class,
        AgentService::class,
        MemoryService::class,
        ToolResultCondenser::class,
        ConversationCondenser::class,
        RoleResolver::class,
    ];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.key', self::APP_KEY);
    }

    protected function tearDown(): void
    {
        if ($this->name() === 'saved_run_state') {
            // The agent loop's journeys leave a handler each behind.
            restore_error_handler();
            restore_exception_handler();
        }
        Str::createUuidsNormally();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * legacy-ids.json: per kind, ids made by the model's own newUniqueId()
     * with the wall-clock instant each was made at, and one row of each kind
     * created through Eloquent, read back exactly as stored. The parent rows
     * those rows need (a user, a conversation, an in-progress run) come first,
     * in insert order. The token's session is the fixture session, and both
     * belong to the fixture user.
     */
    #[Test]
    public function legacy_ids(): void
    {
        $ids = [];
        foreach (self::KINDS as $kind => $class) {
            $ids[$kind] = $this->generatedIds($class);
        }

        Carbon::setTestNow(Carbon::parse(self::CAPTURE_INSTANT, 'UTC'));
        $now = Carbon::now();

        $user = new User();
        $user->forceFill([
            'name' => 'Fixture User',
            'email' => 'fixture-user@example.test',
            'password' => '$2y$04$fixturefixturefixturefixtureOu5u2Yf7yJm3bQe1sQ8o2u5c1G',
        ])->save();

        $conversation = Conversation::create([
            'user_id' => $user->id,
            'title' => 'Fixture conversation',
            'channel' => 'telegram',
        ]);

        $run = AgentRun::create([
            'kind' => 'interactive',
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'end_state' => 'in_progress',
            'started_at' => $now->copy()->subMinutes(10),
            'created_at' => $now->copy()->subMinutes(10),
            'step_count' => 3,
        ]);

        $session = app(McpSessionManager::class)->createSession(
            $user->id,
            '2025-03-26',
            'fixture-client',
            '1.0.0',
            ['tools' => ['listChanged' => false]],
        );

        $token = McpConfirmationToken::create([
            'session_id' => $session->id,
            'tool_name' => 'contacts.destroy',
            'arguments_hash' => hash('sha256', '{"path":{"contact":"fixture"}}'),
            'arguments_snapshot' => ['path' => ['contact' => 'fixture']],
            'expires_at' => $now->copy()->addSeconds(self::TOKEN_EXPIRY_SECONDS),
        ]);

        app(ResumeEventLog::class)->record($run->id, 'resume_started', 3, 1, ['from_step' => 3, 'mode' => 'sync']);
        $event = AgentRunResumeEvent::where('run_id', $run->id)->sole();

        $status = AgentRunStatusMessage::create([
            'run_id' => $run->id,
            'conversation_id' => $conversation->id,
            'channel' => 'telegram',
            'mode' => AgentRunStatusMessage::MODE_EDIT,
            'message_ref' => '4242',
            'messages_sent' => 1,
            'edits' => 2,
            'last_state' => 'working',
            'last_signature' => hash('sha256', 'fixture status'),
            'last_emitted_at' => $now->copy()->subMinutes(5),
        ]);

        $rowIds = [
            'AgentRunResumeEvent' => $event->id,
            'AgentRunStatusMessage' => $status->id,
            'McpConfirmationToken' => $token->id,
            'McpSession' => $session->id,
        ];

        $rows = [
            $this->storedRow('users', $user->id, null),
            $this->storedRow('conversations', $conversation->id, null),
            $this->storedRow('agent_runs', $run->id, null),
            $this->storedRow('mcp_sessions', $session->id, 'McpSession'),
            $this->storedRow('mcp_confirmation_tokens', $token->id, 'McpConfirmationToken'),
            $this->storedRow('agent_run_resume_events', $event->id, 'AgentRunResumeEvent'),
            $this->storedRow('agent_run_status_messages', $status->id, 'AgentRunStatusMessage'),
        ];

        $stored = array_column(array_column($rows, 'row'), null, 'id');
        $this->assertSame($session->id, $stored[$token->id]['session_id'], 'the token belongs to the fixture session');
        $this->assertSame($user->id, $stored[$session->id]['user_id'], 'the session belongs to the fixture user');
        $this->assertSame($user->id, $stored[$run->id]['user_id'], 'the run belongs to the fixture user');
        $this->assertSame($run->id, $stored[$event->id]['run_id'], 'the event is the fixture run\'s');
        $this->assertSame($run->id, $stored[$status->id]['run_id'], 'the status message is the fixture run\'s');

        $kinds = [];
        foreach (self::KINDS as $kind => $class) {
            $this->assertOrderedUuid($rowIds[$kind], microtime(true), 60.0, "{$kind} row id");
            $kinds[$kind] = [
                'class' => $class,
                'table' => (new $class())->getTable(),
                'ids' => $ids[$kind],
                'row_id' => $rowIds[$kind],
            ];
        }

        $this->writeFixture('legacy-ids.json', [
            'captured_on' => ['laravel' => app()->version(), 'php' => PHP_VERSION],
            'capture_instant' => self::CAPTURE_INSTANT,
            'capture_instant_timezone' => 'UTC',
            'token_expiry_seconds' => self::TOKEN_EXPIRY_SECONDS,
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'run_id' => $run->id,
            'kinds' => $kinds,
            'insert_order' => array_column($rows, 'table'),
            'rows' => $rows,
        ]);
    }

    /**
     * replicated-payloads.json: for each model this package replicates, the
     * value the replication bridge publishes when one fixed row is created
     * through Eloquent, decoded, plus the attributes the row was given.
     *
     * Replication is on, with a stand-in for the chain service that records
     * every publish. The clock, the application key and every row id are
     * fixed; the bridge gives each new row an id from Str::uuid(), so the id
     * comes from a uuid factory that returns the fixed one. The values cover
     * every cast these models use. Columns a model hides are never published;
     * the encrypted ones are listed per class as hiddenEncrypted.
     */
    #[Test]
    public function replicated_payloads(): void
    {
        $models = $this->replicatedModels();
        $this->assertEqualsCanonicalizing(array_column(self::REPLICATED, 'class'), array_values($models), 'every replicated model, and only those, has a fixture row');

        Carbon::setTestNow(Carbon::parse(self::CAPTURE_INSTANT, 'UTC'));

        $users = [
            $this->fixtureUser(self::OWNER_ID, 'Fixture Owner', 'fixture-owner@example.test'),
            $this->fixtureUser(self::RECIPIENT_ID, 'Fixture Recipient', 'fixture-recipient@example.test'),
        ];

        $streams = $this->registerStreams(array_merge([User::class], array_column(self::REPLICATED, 'class')));
        $chain = $this->recordingChain();
        config(['eloquent-multichain-bridge.disabled' => false]);

        $entries = [];
        foreach ($this->replicatedAttributes() as $name => $attributes) {
            $class = self::REPLICATED[$name]['class'];
            $id = self::REPLICATED[$name]['id'];
            $before = count($chain->published);

            Str::createUuidsUsing(fn () => Uuid::fromString($id));
            try {
                $model = new $class();
                $model->forceFill($attributes)->save();
            } finally {
                Str::createUuidsNormally();
            }

            $this->assertSame($id, (string) $model->getKey(), "{$name} keeps its fixed id");
            $published = array_slice($chain->published, $before);
            $this->assertCount(1, $published, "{$name}: one publish for one created row");
            [$stream, $key, $value] = $published[0];
            $this->assertSame($streams[$class], $stream, "{$name} is published to its own stream");
            $this->assertSame($id, $key, "{$name} is published under its id");

            $decoded = json_decode(hex2bin($value), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(['tableName', 'tableData'], array_keys($decoded), "{$name}: the published envelope");
            $this->assertSame($model->getTable(), $decoded['tableName']);

            $hidden = array_values(array_filter(
                $model->getHidden(),
                fn (string $column) => ($model->getCasts()[$column] ?? null) === 'encrypted',
            ));
            foreach ($hidden as $column) {
                $this->assertArrayNotHasKey($column, $decoded['tableData'], "{$name}.{$column} is not published");
                $this->assertArrayHasKey($column, $attributes, "{$name}.{$column} was set");
            }

            $entries[$class] = [
                'name' => $name,
                'id' => $id,
                'stream' => $stream,
                'attributes' => $this->exceptKeys($attributes, $hidden),
                'tableName' => $decoded['tableName'],
                'tableData' => $decoded['tableData'],
                'publishedJson' => hex2bin($value),
                'hiddenEncrypted' => $hidden,
                'casts' => $this->castsInUse($model),
            ];
        }

        config(['eloquent-multichain-bridge.disabled' => true]);

        $this->assertSame(
            ['Server' => ['token'], 'McpClientServer' => ['credential']],
            array_filter(array_combine(array_column($entries, 'name'), array_column($entries, 'hiddenEncrypted'))),
            'the two replicated encrypted columns are hidden',
        );

        $this->writeFixture('replicated-payloads.json', [
            'captured_on' => ['laravel' => app()->version(), 'php' => PHP_VERSION],
            'capture_instant' => self::CAPTURE_INSTANT,
            'capture_instant_timezone' => 'UTC',
            'app_key' => self::APP_KEY,
            'model_count' => count($entries),
            'insert_order' => array_merge(['users'], array_map(fn (string $name) => self::REPLICATED[$name]['class'], array_keys(self::REPLICATED))),
            'parents' => [
                'note' => 'Users the rows point at, made with replication off; insert them first.',
                'rows' => array_map(fn (string $id) => $this->storedRow('users', $id, null), $users),
            ],
            'streams' => $streams,
            'cast_coverage' => $this->castCoverage($entries),
            'casts_only_on_models_not_replicated' => $this->castsOnlyElsewhere($models),
            'models' => $entries,
        ]);
    }

    /**
     * encrypted-values.json: for each encrypted column, the fixed plaintext
     * and the row as stored with the fixed application key, so the stored
     * ciphertext can be inserted as it is and read back through the model.
     * Rows are made with replication off, parents first.
     */
    #[Test]
    public function encrypted_values(): void
    {
        Carbon::setTestNow(Carbon::parse(self::CAPTURE_INSTANT, 'UTC'));

        $this->fixtureUser(self::OWNER_ID, 'Fixture Owner', 'fixture-owner@example.test');

        $server = $this->withFixedId(self::REPLICATED['Server']['id'], fn () => Server::create([
            'name' => 'Fixture server',
            'server_url' => 'https://models.example.test/v1/chat/completions',
            'token' => self::SERVER_TOKEN,
            'provider_type' => 'openai',
        ]));

        $mcpServer = $this->withFixedId(self::REPLICATED['McpClientServer']['id'], fn () => McpClientServer::create([
            'name' => 'Fixture tools',
            'transport' => 'streamable_http',
            'url' => 'https://tools.example.test/mcp',
            'args' => [],
            'credential' => self::MCP_SERVER_CREDENTIAL,
            'user_id' => self::OWNER_ID,
        ]));

        $connectionTest = McpClientConnectionTest::create([
            'id' => '00000158-0000-4000-8000-000000000201',
            'user_id' => self::OWNER_ID,
            'transport' => 'streamable_http',
            'url' => 'https://tools.example.test/mcp',
            'args' => [],
            'credential' => self::CONNECTION_TEST_CREDENTIAL,
            'status' => 'passed',
            'tool_count' => 4,
            'started_at' => Carbon::now()->subSeconds(3),
            'finished_at' => Carbon::now(),
        ]);

        $columns = [];
        foreach ([
            [$server, 'token', self::SERVER_TOKEN, true],
            [$mcpServer, 'credential', self::MCP_SERVER_CREDENTIAL, true],
            [$connectionTest, 'credential', self::CONNECTION_TEST_CREDENTIAL, false],
        ] as [$model, $column, $plaintext, $replicated]) {
            $class = get_class($model);
            $stored = $this->storedRow($model->getTable(), (string) $model->getKey(), null)['row'];
            $ciphertext = $stored[$column];

            $this->assertIsString($ciphertext);
            $this->assertLessThanOrEqual(255, strlen($ciphertext), "{$class}.{$column}: the ciphertext fits a 255-character column");
            $this->assertNotSame($plaintext, $ciphertext, "{$class}.{$column} is stored encrypted");
            $this->assertSame(['iv', 'value', 'mac', 'tag'], array_keys(json_decode(base64_decode($ciphertext), true)), "{$class}.{$column}: the stored envelope");
            $this->assertSame($plaintext, $class::query()->findOrFail($model->getKey())->getAttribute($column), "{$class}.{$column} reads back");

            $columns[] = [
                'class' => $class,
                'table' => $model->getTable(),
                'column' => $column,
                'replicated' => $replicated,
                'plaintext' => $plaintext,
                'ciphertext' => $ciphertext,
                'row' => $stored,
            ];
        }

        $this->writeFixture('encrypted-values.json', [
            'captured_on' => ['laravel' => app()->version(), 'php' => PHP_VERSION],
            'capture_instant' => self::CAPTURE_INSTANT,
            'capture_instant_timezone' => 'UTC',
            'app_key' => self::APP_KEY,
            'cipher' => config('app.cipher'),
            'insert_order' => ['users', 'llm_servers', 'mcp_client_servers', 'mcp_client_connection_tests'],
            'parents' => [$this->storedRow('users', self::OWNER_ID, null)],
            'columns' => $columns,
        ]);
    }

    /**
     * saved-run-state.json: the rows a Laravel 11 node holds for four tasks,
     * exactly as stored, each state reached through the code that really
     * reaches it (the agent loop with a scripted model, a worker killed at a
     * wired point with the tables put back as the kill left them, the resume
     * sweep, the end-conversation endpoint, the progress job):
     *
     * 1. paused, waiting on a pending web question (streamed turn asking it);
     * 2. interrupted: killed, resumed by the sweep, killed again, its lease
     *    lapsed; a checkpointed open step and its resume events;
     * 3. stopped: killed, resumed, killed again, cancelled by its user, then
     *    closed stopped_early by the sweep, with its resume events;
     * 4. in progress in a Telegram conversation, its status message emitted
     *    once and due again.
     *
     * The clock is frozen and moved; the capture instant is the clock when
     * the rows are read, which the rows' times are relative to.
     */
    #[Test]
    public function saved_run_state(): void
    {
        $state = $this->buildSavedRunState(self::RUN_STATE_START);
        $runs = $state['runs'];

        $tables = $this->runStateRows($runs, array_values($state['conversations']));

        $this->writeFixture('saved-run-state.json', [
            'captured_on' => ['laravel' => app()->version(), 'php' => PHP_VERSION],
            'started_at' => self::RUN_STATE_START,
            'capture_instant' => $state['capture_instant'],
            'capture_instant_timezone' => 'UTC',
            'user_id' => $state['user_id'],
            'runs' => $runs,
            'conversations' => $state['conversations'],
            'question_id' => $state['question_id'],
            'insert_order' => array_keys($tables),
            'tables' => $tables,
            'other_tables_with_rows' => $this->otherTablesWithRows(array_keys($tables)),
        ]);
    }

    /**
     * container-resolution.json: what the container hands a class whose
     * constructor has a parameter typed with a class or interface and
     * defaulting to null, and the job, command and controller methods with
     * such a parameter.
     *
     * Under `classes`, every concrete class under src/ with such a
     * constructor parameter, resolved from the container: per parameter,
     * whether the property named after it holds a value, and that value's
     * class. A class this cannot be done for is listed under `excluded`
     * with the reason: one the container never builds, one it cannot
     * resolve, one with no property named after the parameter.
     *
     * Under `methods`, every public handle() or __invoke() of a concrete
     * class under src/, and every public method of a controller, with such
     * a parameter (class, method, parameter, type). Nothing is called.
     */
    #[Test]
    public function container_resolution(): void
    {
        $classes = $this->sourceClasses();

        $resolved = [];
        $excluded = [];
        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInstantiable() || $reflection->getConstructor() === null) {
                continue;
            }
            $parameters = array_values(array_filter(
                $reflection->getConstructor()->getParameters(),
                fn (ReflectionParameter $parameter) => $this->hasNullClassDefault($parameter),
            ));
            if ($parameters === []) {
                continue;
            }

            if (isset(self::NEVER_CONTAINER_BUILT[$class])) {
                $excluded[] = ['class' => $class, 'reason' => self::NEVER_CONTAINER_BUILT[$class]];
                continue;
            }

            $missing = array_values(array_filter(
                $parameters,
                fn (ReflectionParameter $parameter) => !$reflection->hasProperty($parameter->getName()),
            ));
            if ($missing !== []) {
                $excluded[] = [
                    'class' => $class,
                    'reason' => 'no property named after the parameter to read what arrived: $'
                        .implode(', $', array_map(fn (ReflectionParameter $parameter) => $parameter->getName(), $missing))
                        .($reflection->isSubclassOf(Throwable::class) ? ' (an exception, made with new and thrown, never built by the container)' : ''),
                ];
                continue;
            }

            try {
                $instance = $this->app->make($class);
            } catch (Throwable $e) {
                $excluded[] = [
                    'class' => $class,
                    'reason' => 'cannot be resolved from the container, which has nothing to give its required parameters (it is made with new): '
                        .get_class($e).': '.$e->getMessage(),
                ];
                continue;
            }

            $arrived = [];
            foreach ($parameters as $parameter) {
                $property = $reflection->getProperty($parameter->getName());
                $value = $property->isInitialized($instance) ? $property->getValue($instance) : null;
                $arrived[] = [
                    'parameter' => $parameter->getName(),
                    'position' => $parameter->getPosition(),
                    'type' => $parameter->getType()->getName(),
                    'non_null' => $value !== null,
                    'class' => is_object($value) ? get_class($value) : null,
                ];
            }
            $resolved[] = [
                'class' => $class,
                'bound' => $this->app->bound($class),
                'parameters' => $arrived,
            ];
        }

        $methods = $this->methodsWithNullClassDefaults($classes);

        $resolvedNames = array_column($resolved, 'class');
        foreach (self::EXPECTED_RESOLVED as $class) {
            if (!in_array($class, $resolvedNames, true)) {
                throw new RuntimeException("{$class} was expected among the resolved classes and is not.");
            }
        }
        foreach (array_keys(self::NEVER_CONTAINER_BUILT) as $class) {
            if (!in_array($class, array_column($excluded, 'class'), true)) {
                throw new RuntimeException("{$class} was expected among the excluded classes and is not.");
            }
        }
        if (!in_array(['class' => RunSequenceStageJob::class, 'method' => 'handle', 'parameter' => 'schemaValidator', 'type' => SchemaValidator::class], $methods, true)) {
            throw new RuntimeException('RunSequenceStageJob::handle()\'s $schemaValidator was expected among the methods and is not.');
        }

        $this->writeFixture('container-resolution.json', [
            'captured_on' => ['laravel' => app()->version(), 'php' => PHP_VERSION],
            'rules' => [
                'source_classes' => 'every PSR-4 class file under src/ (ClarionApp\\LlmClient\\), Migrations/ and Routes.php left out; App\\Http\\Controllers\\Controller is the tests\' empty stub',
                'parameter' => 'a parameter whose type is a single class or interface name (nullable or not), with a default value of null',
                'classes' => 'instantiable classes whose constructor has such a parameter, resolved with app()->make(); each parameter read from the property of the same name (null when uninitialised); `bound` only says whether the class had an explicit container binding when captured',
                'methods' => 'public non-static handle() and __invoke() of every instantiable source class, and every public non-static method other than the constructor of every instantiable class under ClarionApp\\LlmClient\\Controllers\\, declared in a ClarionApp\\LlmClient\\ class, with such a parameter; sorted by class, method, parameter position',
            ],
            'source_class_count' => count($classes),
            'classes' => $resolved,
            'excluded' => $excluded,
            'methods' => $methods,
        ]);
    }

    /**
     * schedule.json: every event this package registers on the scheduler,
     * in registration order, read from the resolved Schedule: the artisan
     * command line, the cron expression, the overlap mutex and its expiry
     * in minutes, the background flag and the one-server flag.
     */
    #[Test]
    public function schedule(): void
    {
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (!preg_match("/^.*?'?artisan'?\\s+(llm-client:.*)$/", (string) $event->command, $match)) {
                continue;
            }
            $events[] = [
                'command' => $match[1],
                'expression' => $event->expression,
                'without_overlapping' => $event->withoutOverlapping,
                'expires_at' => $event->expiresAt,
                'run_in_background' => $event->runInBackground,
                'on_one_server' => $event->onOneServer,
            ];
        }

        $commands = array_column($events, 'command');
        if ($events === [] || count($commands) !== count(array_unique($commands))) {
            throw new RuntimeException('Expected each llm-client command scheduled once: '.implode(', ', $commands));
        }
        foreach ($commands as $command) {
            if (!array_key_exists($command, \Illuminate\Support\Facades\Artisan::all())) {
                throw new RuntimeException("{$command} is scheduled but not registered.");
            }
        }

        $this->writeFixture('schedule.json', [
            'captured_on' => ['laravel' => app()->version(), 'php' => PHP_VERSION],
            'event_count' => count($events),
            'events' => $events,
        ]);
    }

    /**
     * The class names of the PSR-4 files under src/, sorted. Found by file
     * name only; each must load.
     *
     * @return list<class-string>
     */
    private function sourceClasses(): array
    {
        $src = dirname(__DIR__, 3).'/src';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($src) + 1);
            if (!str_ends_with($relative, '.php') || str_starts_with($relative, 'Migrations/') || $relative === 'Routes.php') {
                continue;
            }
            $class = 'ClarionApp\\LlmClient\\'.str_replace('/', '\\', substr($relative, 0, -4));
            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                throw new RuntimeException("{$relative} does not load as {$class}.");
            }
            $classes[] = $class;
        }
        sort($classes, SORT_STRING);

        return $classes;
    }

    private function hasNullClassDefault(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && $parameter->isDefaultValueAvailable()
            && $parameter->getDefaultValue() === null;
    }

    /**
     * @param list<class-string> $classes
     * @return list<array{class: string, method: string, parameter: string, type: string}>
     */
    private function methodsWithNullClassDefaults(array $classes): array
    {
        $found = [];
        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInstantiable()) {
                continue;
            }
            $controller = str_starts_with($class, 'ClarionApp\\LlmClient\\Controllers\\');
            $methods = $reflection->getMethods(ReflectionMethod::IS_PUBLIC);
            usort($methods, fn (ReflectionMethod $a, ReflectionMethod $b) => strcmp($a->getName(), $b->getName()));
            foreach ($methods as $method) {
                if ($method->isStatic() || $method->isConstructor()
                    || !str_starts_with($method->getDeclaringClass()->getName(), 'ClarionApp\\LlmClient\\')) {
                    continue;
                }
                if (!$controller && !in_array($method->getName(), ['handle', '__invoke'], true)) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    if ($this->hasNullClassDefault($parameter)) {
                        $found[] = [
                            'class' => $class,
                            'method' => $method->getName(),
                            'parameter' => $parameter->getName(),
                            'type' => $parameter->getType()->getName(),
                        ];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Row counts of the tables the journeys also wrote to but the fixture
     * does not hold (usage, tracing, memory), for whoever reads it back.
     *
     * @param list<string> $captured
     * @return array<string, int>
     */
    private function otherTablesWithRows(array $captured): array
    {
        $counts = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (in_array($name, $captured, true) || $name === 'migrations' || str_starts_with($name, 'sqlite_')) {
                continue;
            }
            $count = DB::table($name)->count();
            if ($count > 0) {
                $counts[$name] = $count;
            }
        }
        ksort($counts);

        return $counts;
    }

    /**
     * The stored rows of the four tasks and of the rows they hang from,
     * table by table in insert order (parents first), each row exactly as
     * the database holds it.
     *
     * @param array<string, string> $runs
     * @param list<string> $conversations
     * @return array<string, list<array<string, mixed>>>
     */
    private function runStateRows(array $runs, array $conversations): array
    {
        $runIds = array_values($runs);
        $userIds = DB::table('conversations')->whereIn('id', $conversations)->pluck('user_id')->unique()->values()->all();
        $serverIds = DB::table('conversations')->whereIn('id', $conversations)->pluck('server_id')->unique()->values()->all();

        $select = [
            'users' => fn () => DB::table('users')->whereIn('id', $userIds),
            'llm_servers' => fn () => DB::table('llm_servers')->whereIn('id', $serverIds),
            'conversations' => fn () => DB::table('conversations')->whereIn('id', $conversations),
            'messages' => fn () => DB::table('messages')->whereIn('conversation_id', $conversations),
            'agent_runs' => fn () => DB::table('agent_runs')->whereIn('id', $runIds),
            'task_budgets' => fn () => DB::table('task_budgets')->whereIn('root_run_id', $runIds),
            'task_budget_events' => fn () => DB::table('task_budget_events')->whereIn('task_budget_id', DB::table('task_budgets')->whereIn('root_run_id', $runIds)->select('id')),
            'agent_run_steps' => fn () => DB::table('agent_run_steps')->whereIn('run_id', $runIds),
            'agent_run_messages' => fn () => DB::table('agent_run_messages')->whereIn('run_id', $runIds),
            'agent_run_actions' => fn () => DB::table('agent_run_actions')->whereIn('run_id', $runIds),
            'agent_questions' => fn () => DB::table('agent_questions')->whereIn('run_id', $runIds),
            'agent_run_resume_events' => fn () => DB::table('agent_run_resume_events')->whereIn('run_id', $runIds),
            'agent_run_status_messages' => fn () => DB::table('agent_run_status_messages')->whereIn('run_id', $runIds),
        ];

        $tables = [];
        foreach ($select as $table => $query) {
            $order = Schema::hasColumn($table, 'created_at') ? 'created_at' : 'id';
            $tables[$table] = $query()->orderBy($order)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $tables;
    }

    /**
     * The models under src/Models that use the replication bridge.
     *
     * @return array<string, class-string<Model>> short name => class
     */
    private function replicatedModels(): array
    {
        $models = [];
        foreach (glob(dirname(__DIR__, 3).'/src/Models/*.php') as $file) {
            $class = 'ClarionApp\\LlmClient\\Models\\'.basename($file, '.php');
            if (!class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            if (in_array(EloquentMultiChainBridge::class, class_uses_recursive($class), true)) {
                $models[basename($file, '.php')] = $class;
            }
        }

        return $models;
    }

    /** A user row, made with replication off, at a fixed id. */
    private function fixtureUser(string $id, string $name, string $email): string
    {
        $user = $this->withFixedId($id, function () use ($name, $email) {
            $user = new User();
            $user->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => '$2y$04$fixturefixturefixturefixtureOu5u2Yf7yJm3bQe1sQ8o2u5c1G',
            ])->save();

            return $user;
        });
        $this->assertSame($id, (string) $user->id);

        return $id;
    }

    /** Run $make with every new uuid being $id, so a row the bridge stamps keeps the fixed id. */
    private function withFixedId(string $id, callable $make): Model
    {
        Str::createUuidsUsing(fn () => Uuid::fromString($id));
        try {
            return $make();
        } finally {
            Str::createUuidsNormally();
        }
    }

    /**
     * A stream registration per class, as the bridge looks it up, in a table
     * of its own made here (the bridge's provider is not loaded in tests).
     *
     * @param list<class-string> $classes
     * @return array<class-string, string> class => stream
     */
    private function registerStreams(array $classes): array
    {
        if (!Schema::hasTable('data_stream_registries')) {
            Schema::create('data_stream_registries', function ($table) {
                $table->uuid('id')->primary();
                $table->timestamps();
                $table->softDeletes();
                $table->uuid('data_stream');
                $table->string('class_name');
            });
        }

        $streams = [];
        foreach (array_values($classes) as $i => $class) {
            $streams[$class] = sprintf('5743ea30-0158-4000-8000-%012d', $i + 1);
            DB::table('data_stream_registries')->insert([
                'id' => sprintf('d5000158-0000-4000-8000-%012d', $i + 1),
                'data_stream' => $streams[$class],
                'class_name' => $class,
                'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
                'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);
        }

        return $streams;
    }

    /** A stand-in for the chain service that records each publish as [stream, key, value]. */
    private function recordingChain(): object
    {
        $chain = new class {
            /** @var list<array{0: string, 1: string, 2: string}> */
            public array $published = [];

            public function publish($stream, $key, $value)
            {
                $this->published[] = [$stream, $key, $value];

                return 'fixture-txid-'.count($this->published);
            }

            public function liststreams($stream)
            {
                return [['name' => $stream]];
            }

            public function __call($method, $arguments)
            {
                throw new RuntimeException("The chain stand-in was asked for {$method}.");
            }
        };

        MultiChain::swap($chain);

        return $chain;
    }

    /**
     * The fixed values each replicated row is given, in insert order. Every
     * cast in use is covered, nullable columns that point nowhere stay null,
     * and text carries unicode, quotes and slashes.
     *
     * @return array<string, array<string, mixed>>
     */
    private function replicatedAttributes(): array
    {
        $id = fn (string $name) => self::REPLICATED[$name]['id'];
        $text = 'Fixture text: “quotes”, ünïcode ✓, a/slash and a \\backslash';

        return [
            'Server' => [
                'name' => 'Fixture server ✓',
                'server_url' => 'https://models.example.test/v1/chat/completions',
                'token' => self::SERVER_TOKEN,
                'provider_type' => 'anthropic',
            ],
            'LanguageModel' => [
                'name' => 'fixture-model/large',
                'server_id' => $id('Server'),
            ],
            'RoleAssignment' => [
                'role' => 'judge',
                'user_id' => self::OWNER_ID,
                'server_id' => $id('Server'),
                'model' => 'fixture-model/large',
            ],
            'Agent' => [
                'user_id' => self::OWNER_ID,
                'name' => 'Fixture agent ✓',
                'current_version_id' => $id('AgentVersion'),
                'linked_repository_path' => '/srv/agents/fixture-repo',
                'linked_file_path' => 'agents/fixture.agent.md',
                'linked_synced_file_hash' => hash('sha256', 'fixture agent file'),
                'cloned_from_agent_id' => null,
                'is_active' => true,
                'is_default_handler' => false,
            ],
            'AgentVersion' => [
                'agent_id' => $id('Agent'),
                'version_number' => 3,
                'raw_definition' => "---\nname: Fixture agent ✓\n---\n{$text}\n",
                'content_hash' => hash('sha256', 'fixture agent version 3'),
                'source' => 'git',
                'changed_by_user_id' => self::OWNER_ID,
                'restored_from_version_id' => null,
                'git_commit_hash' => sha1('fixture commit'),
                'git_author_name' => 'Fixture Äuthor',
                'git_committed_at' => '2026-12-20 08:15:30.654321',
            ],
            'AgentHelperAssignment' => [
                'parent_agent_id' => $id('Agent'),
                'helper_agent_id' => $id('Agent'),
                'owner_user_id' => self::OWNER_ID,
            ],
            'AgentShareGrant' => [
                'agent_id' => $id('Agent'),
                'owner_user_id' => self::OWNER_ID,
                'recipient_user_id' => self::RECIPIENT_ID,
                'permission' => 'use',
            ],
            'CapabilityOffering' => [
                'offered_agent_id' => $id('Agent'),
                'caller_agent_id' => $id('Agent'),
                'owner_user_id' => self::OWNER_ID,
                'capability_name' => 'summarise_release_notes',
                'capability_description' => $text,
                'input_description' => 'A path such as docs/release/notes.md',
            ],
            'CodingProject' => [
                'user_id' => self::OWNER_ID,
                'name' => 'Fixture project ✓',
                'root_path' => '/home/fixture/projects/upgrade',
                'test_command' => 'vendor/bin/phpunit --testdox',
                'confirmation_relaxed' => false,
                'command_allowlist' => ['composer', 'vendor/bin/phpunit', 'php artisan test', 'grep "ü"'],
                'network_enabled' => true,
                'time_limit_override_seconds' => 600,
                'memory_limit_override_mb' => 2048,
                'cpu_limit_override' => '1.50',
                'pids_limit_override' => 256,
                'disk_limit_override_mb' => null,
                'output_cap_override_bytes' => 1048576,
            ],
            'SchedulerTrigger' => [
                'user_id' => self::OWNER_ID,
                'agent_id' => $id('Agent'),
                'name' => 'Fixture trigger ✓',
                'kind' => 'condition',
                'schedule_expression' => '*/15 * * * *',
                'condition_operation_id' => 'llmClient.agents.index',
                'condition_path' => 'data/0/name',
                'condition_comparator' => 'contains',
                'condition_value' => 'ü/ä',
                'last_condition_state' => false,
                'last_evaluated_at' => '2026-12-22 11:59:59.999999',
                'defined_work' => $text,
                'retry_limit' => 3,
                'is_active' => true,
            ],
            'Conversation' => [
                'server_id' => $id('Server'),
                'title' => 'Fixture conversation: '.$text,
                'model' => 'fixture-model/large',
                'character' => 'assistant',
                'user_id' => self::OWNER_ID,
                'is_processing' => false,
                'channel' => 'web',
                'provider_override' => 'llama.cpp',
                'ended_at' => '2026-12-22 12:30:00.500000',
                'agent_id' => $id('Agent'),
                'agent_version_id' => $id('AgentVersion'),
                'routing_reason' => 'explicit',
                'routing_disclosed_at' => '2026-12-22 12:00:01.000001',
                'coding_project_id' => $id('CodingProject'),
                'scheduler_trigger_id' => $id('SchedulerTrigger'),
                'active_task_budget_id' => null,
            ],
            // Only the columns the package's migrations make: the test
            // schema's messages table has three more (tool_calls, parent_id,
            // sequence_number) that no node's database has.
            'Message' => [
                'conversation_id' => $id('Conversation'),
                'role' => 'assistant',
                'content' => $text,
                'user' => 'Fixture Owner',
                'responseTime' => 1234,
                'tool_data' => [
                    'kind' => 'tool_result',
                    'path' => '/api/clarion-app/notes/ü',
                    'nested' => ['list' => [1, 2.5, true, null, 'ä/ö'], 'empty' => [], 'map' => ['a/b' => 'c\\d']],
                ],
                'agent_id' => $id('Agent'),
                'agent_version_id' => $id('AgentVersion'),
                'run_id' => null,
            ],
            'EpisodicMemory' => [
                'user_id' => self::OWNER_ID,
                'conversation_id' => $id('Conversation'),
                'summary' => $text,
                'topics' => ['upgrade', 'ünïcode', 'a/b'],
                'protected' => true,
                'word_count' => 120,
                'summary_word_count' => 12,
                'embedding' => [0.125, -0.5, 1.0, 0.33333333],
            ],
            'DeclarativeMemory' => [
                'user_id' => self::OWNER_ID,
                'type' => 'preference',
                'content' => $text,
                'source' => 'user_stated',
                'confidence_level' => 80,
                'embedding' => [-0.25, 0.0, 0.75, 0.12345678],
            ],
            'FeedbackSignal' => [
                'user_id' => self::OWNER_ID,
                'source_event_id' => '00000158-0000-4000-8000-000000000301',
                'conversation_id' => $id('Conversation'),
                'signal_type' => 'correction',
                'pattern_key' => 'tone.formal',
                'raw_context' => $text,
                'processed_at' => '2026-12-22 12:34:00.000123',
            ],
            'FeedbackExtractionLog' => [
                'user_id' => self::OWNER_ID,
                'declarative_memory_id' => $id('DeclarativeMemory'),
                'pattern_key' => 'tone.formal',
                'signals_count' => 3,
                'signal_ids' => [$id('FeedbackSignal')],
                'confidence_score' => 85,
                'outcome' => 'proposed',
                'llm_call_id' => '00000158-0000-4000-8000-000000000302',
            ],
            'FeedbackOptOut' => [
                'user_id' => self::OWNER_ID,
                'pattern_key' => 'tone.casual',
            ],
            'EvalSuite' => [
                'name' => 'Fixture suite ✓',
                'agent_identifier' => 'fixture-agent/v3',
            ],
            'EvalCase' => [
                'suite_id' => $id('EvalSuite'),
                'current_version_id' => $id('EvalCaseVersion'),
            ],
            'EvalCaseVersion' => [
                'case_id' => $id('EvalCase'),
                'version_number' => 1,
                'given' => $text,
                'expected_behavior' => 'Answers with the path docs/ü.md',
                'expectations' => [
                    ['kind' => 'contains', 'value' => 'docs/ü.md'],
                    ['kind' => 'tool_called', 'value' => ['name' => 'execute_operation', 'times' => 1]],
                ],
            ],
            'McpClientServer' => [
                'name' => 'Fixture tools ✓',
                'transport' => 'streamable_http',
                'url' => 'https://tools.example.test/mcp?x=ü&y=a/b',
                'command' => null,
                'args' => ['--root', '/srv/ü', ['nested' => true]],
                'credential' => self::MCP_SERVER_CREDENTIAL,
                'user_id' => self::OWNER_ID,
            ],
            'ModelPrice' => [
                'provider_type' => 'anthropic',
                'model' => 'fixture-model/large',
                'reused_input_rate' => '0.0000003',
                'fresh_input_rate' => '0.00000300',
                'output_rate' => '15.5',
                'effective_from' => '2026-01-01 00:00:00.000000',
                'effective_until' => '2026-12-31 23:59:59.999999',
            ],
            'ReductionStep' => [
                'axis' => 'spend',
                'threshold_ratio' => '0.75',
                'substitute_model' => 'fixture-model/small',
                'substitute_server_id' => $id('Server'),
                'withheld_tools' => ['web_search', 'code/exec'],
                'history_budget_ratio' => '0.5000',
                'enabled' => true,
            ],
            'RateLimit' => [
                'scope_type' => 'user',
                'scope_id' => self::OWNER_ID,
                'max_requests' => 120,
                'window_seconds' => 3600,
                'waived' => false,
            ],
            'SpendingCeiling' => [
                'scope_type' => 'user',
                'scope_id' => self::OWNER_ID,
                'amount' => '25.5',
                'period_type' => 'month',
                'enforcement_mode' => 'block',
                'approach_threshold' => '0.8',
                'waived' => false,
            ],
            'ConversationWorkCeiling' => [
                'scope_type' => 'user',
                'scope_id' => self::OWNER_ID,
                'max_work_units' => 500,
                'window_seconds' => 86400,
                'waived' => true,
            ],
        ];
    }

    /** The model's casts, without the soft-delete column every replicated model has. */
    private function castsInUse(Model $model): array
    {
        $casts = $model->getCasts();
        unset($casts[$model->getKeyName()]);
        foreach (['getProviderTypeAttribute' => 'provider_type', 'getTransportAttribute' => 'transport', 'getRoleAttribute' => 'role'] as $accessor => $column) {
            if (method_exists($model, $accessor)) {
                $casts[$column] = 'enum accessor';
            }
        }
        ksort($casts);

        return $casts;
    }

    /**
     * Each cast in use, with the model columns that carry a value of it.
     *
     * @return array<string, list<string>>
     */
    private function castCoverage(array $entries): array
    {
        $coverage = [];
        foreach ($entries as $entry) {
            foreach ($entry['casts'] as $column => $cast) {
                $set = array_key_exists($column, $entry['attributes']) || in_array($column, $entry['hiddenEncrypted'], true);
                $value = $entry['attributes'][$column] ?? null;
                if ($column === 'deleted_at') {
                    $coverage[$cast.' (null)'][] = "{$entry['name']}.{$column}";
                } elseif ($set && ($value !== null || in_array($column, $entry['hiddenEncrypted'], true))) {
                    $coverage[$cast][] = "{$entry['name']}.{$column}";
                } else {
                    $coverage[$cast.' (null)'][] = "{$entry['name']}.{$column}";
                }
            }
        }
        ksort($coverage);

        return $coverage;
    }

    /**
     * Casts used by models under src/Models that are not replicated, and by
     * no replicated model, with the models that use them.
     *
     * @param array<string, class-string<Model>> $replicated
     * @return array<string, list<string>>
     */
    private function castsOnlyElsewhere(array $replicated): array
    {
        $kind = fn (string $cast) => enum_exists($cast) ? 'backed enum '.$cast : $cast;

        $onReplicated = [];
        foreach ($replicated as $class) {
            foreach ((new $class())->getCasts() as $cast) {
                $onReplicated[$kind($cast)] = true;
            }
        }

        $elsewhere = [];
        foreach (glob(dirname(__DIR__, 3).'/src/Models/*.php') as $file) {
            $class = 'ClarionApp\\LlmClient\\Models\\'.basename($file, '.php');
            if (in_array($class, $replicated, true) || !class_exists($class) || (new ReflectionClass($class))->isAbstract() || !is_subclass_of($class, Model::class)) {
                continue;
            }
            foreach ((new $class())->getCasts() as $cast) {
                if (!isset($onReplicated[$kind($cast)])) {
                    $elsewhere[$kind($cast)][] = basename($file, '.php');
                }
            }
        }
        ksort($elsewhere);

        return array_map(fn (array $models) => array_values(array_unique($models)), $elsewhere);
    }

    private function exceptKeys(array $values, array $keys): array
    {
        return array_diff_key($values, array_flip($keys));
    }

    /**
     * Ids from the model's own newUniqueId(), each with the wall-clock time it
     * was made at. Neither the framework's id generator nor its time prefix
     * reads Carbon's test clock, so these are real times.
     *
     * @param class-string<Model> $class
     * @return list<array{id: string, made_at: string, comb_time: string}>
     */
    private function generatedIds(string $class): array
    {
        $ids = [];
        for ($i = 0; $i < self::IDS_PER_KIND; $i++) {
            $id = (new $class())->newUniqueId();
            $madeAt = microtime(true);
            $this->assertOrderedUuid($id, $madeAt, 2.0, "{$class} id {$i}");

            $ids[] = [
                'id' => $id,
                'made_at' => $this->utc($madeAt),
                'comb_time' => $this->utc($this->combSeconds($id)),
            ];
            usleep(1000);
        }

        return $ids;
    }

    /**
     * Version nibble 4, RFC 4122 variant, and a first 48 bits that read as a
     * time in units of 10 µs within the given number of seconds of $around.
     */
    private function assertOrderedUuid(string $id, float $around, float $within, string $what): void
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id) !== 1) {
            throw new RuntimeException("{$what} {$id} is not a version-4 RFC 4122 UUID.");
        }

        $offset = abs($this->combSeconds($id) - $around);
        if ($offset > $within) {
            throw new RuntimeException("{$what} {$id}: its time prefix is {$offset} s from the time it was made.");
        }
    }

    /** The first 48 bits of a COMB id, read as seconds since the epoch. */
    private function combSeconds(string $id): float
    {
        return hexdec(substr(str_replace('-', '', $id), 0, 12)) / 100000;
    }

    private function utc(float $seconds): string
    {
        return Carbon::createFromFormat('U.u', sprintf('%.6F', $seconds), 'UTC')->format('Y-m-d H:i:s.u');
    }

    /**
     * One row as the database holds it, column by column.
     *
     * @return array{table: string, kind: ?string, row: array<string, mixed>}
     */
    private function storedRow(string $table, string $id, ?string $kind): array
    {
        $row = DB::table($table)->where('id', $id)->sole();

        return ['table' => $table, 'kind' => $kind, 'row' => (array) $row];
    }

    private function writeFixture(string $file, array $data): void
    {
        $json = json_encode($this->sortKeys($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        file_put_contents(__DIR__.'/'.$file, $json."\n");

        $this->assertFileExists(__DIR__.'/'.$file);
    }

    private function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($entry) => $this->sortKeys($entry), $value);
    }
}
