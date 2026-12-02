<?php

namespace Tests\RealProcess\Support;

use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\LlmClient\Services\McpToolRegistry;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\GeneratorConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application;

/**
 * The one installation every live process boots: the package against the
 * run-created database, with the queue, cache and scheduler of a real install.
 *
 * It never migrates. The test case's harness has already migrated the
 * throwaway database; a process whose connection does not land on that
 * database refuses to start (exit 78).
 */
class LiveApplication extends Application
{
    public const REFUSED_EXIT_CODE = 78;

    /** @var array<string, mixed> */
    public static array $live = [];

    /** @return array<string, mixed> */
    public static function readConfig(string $path): array
    {
        $config = json_decode((string) file_get_contents($path), true);
        if (!is_array($config)) {
            fwrite(STDERR, "live installation refused: LIVE_CONFIG is unreadable\n");
            exit(self::REFUSED_EXIT_CODE);
        }

        return $config;
    }

    /** @return \Illuminate\Foundation\Application */
    public static function boot(string $configPath)
    {
        $config = self::readConfig($configPath);
        self::$live = $config;

        foreach (($config['env'] ?? []) as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $providers = [LlmClientServiceProvider::class];
        $telegram = self::telegramSource($config);
        if ($telegram !== null) {
            TelegramSource::register($telegram);
            $providers[] = TelegramSource::PROVIDER;
        }

        $app = static::create(options: ['extra' => ['providers' => $providers]]);

        // A package may configure the api guard while it boots; the live guard wins.
        $app['config']->set('auth.guards.api', ['driver' => 'live', 'provider' => 'users']);
        $app['auth']->forgetGuards();

        $app->singleton(
            McpToolExecutor::class,
            fn () => new LiveLedgerToolExecutor(
                $app->make(McpToolRegistry::class),
                null,
                fn ($user) => 'live-token-' . $user->id,
            ),
        );

        // The operation catalogue holds the two ledger operations, as the
        // trial application of the fault-injection test does.
        $document = self::ledgerDocument();
        (new \ReflectionClass(\ClarionApp\Backend\ApiManager::class))->getProperty('apiDocsCache')->setValue(null, $document);
        $app->instance(Generator::class, new class($document) extends Generator {
            public function __construct(private array $document)
            {
            }

            public function __invoke(?GeneratorConfig $config = null): array
            {
                return $this->document;
            }
        });

        // Test-only authentication: a bearer token from the live token map, or
        // a token minted by the stand-in token factory (Telegram's createToken()).
        $app['auth']->viaRequest('live', function (Request $request) use ($config) {
            $token = (string) $request->bearerToken();
            $userId = $config['live_tokens'][$token] ?? LiveTokenFactory::userFor($token, (string) $config['app_key']);

            return $userId === null ? null : \ClarionApp\Backend\Models\User::find($userId);
        });

        if ($telegram !== null) {
            TelegramSource::bindStandIns($app, $config);
        }

        return $app;
    }

    /** @param array<string, mixed> $config */
    public static function telegramSource(array $config): ?string
    {
        $source = $config['telegram_src'] ?? null;

        return is_string($source) && $source !== '' && is_dir($source) ? $source : null;
    }

    /** @return array<string, mixed> */
    public static function ledgerDocument(): array
    {
        return [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Ledger API', 'version' => '1.0.0'],
            'paths' => [
                '/ledger/write' => ['post' => ['operationId' => 'ledger.write', 'summary' => 'Write to the ledger (effectful)', 'parameters' => [], 'responses' => ['200' => ['description' => 'Success']]]],
                '/ledger/read' => ['get' => ['operationId' => 'ledger.read', 'summary' => 'Read from the ledger (effect-free)', 'parameters' => [], 'responses' => ['200' => ['description' => 'Success']]]],
            ],
        ];
    }

    protected function defineEnvironment($app)
    {
        $app->singleton('multichain', function () {
            return new class {
                public function __call($method, $arguments)
                {
                    return null;
                }

                public function publish($stream, $key, $value)
                {
                    return 'stub-txid';
                }

                public function liststreams($stream)
                {
                    throw new \Exception('not found');
                }

                public function create($type, $name, $private)
                {
                    return null;
                }

                public function subscribe($stream)
                {
                    return null;
                }
            };
        });

        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }
    }

    protected function getEnvironmentSetUp($app)
    {
        $live = static::$live;
        $cfg = $app['config'];

        // Before any provider boots: the connection must land on the database
        // this run created.
        $app->booting(static function () use ($live): void {
            self::assertRunCreatedDatabase((string) ($live['expected_database'] ?? ''));
        });

        $cfg->set('app.key', $live['app_key']);
        $cfg->set('app.url', $live['web_url']);
        $cfg->set('app.timezone', 'UTC');
        $cfg->set('database.default', 'mysql');
        $cfg->set('database.connections.mysql', $live['connection']);
        $cfg->set('eloquent-multichain-bridge.disabled', true);

        // Queue and cache as an install has them: shared across processes and persistent.
        $stream = (int) ($live['config']['llm-client.resume.stream_job_timeout_seconds'] ?? 600);
        $cfg->set('queue.default', 'database');
        $cfg->set('queue.connections.database', [
            'driver' => 'database',
            'connection' => 'mysql',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => $stream + 60,
            'after_commit' => false,
        ]);
        $cfg->set('queue.failed', ['driver' => 'null']);
        $cfg->set('cache.default', 'database');
        $cfg->set('cache.stores.database', [
            'driver' => 'database',
            'connection' => 'mysql',
            'table' => 'cache',
            'lock_connection' => 'mysql',
            'lock_table' => 'cache_locks',
        ]);
        $cfg->set('broadcasting.default', 'null');

        $cfg->set('logging.default', 'live_stderr');
        $cfg->set('logging.channels.live_stderr', [
            'driver' => 'monolog',
            'handler' => \Monolog\Handler\StreamHandler::class,
            'with' => ['stream' => 'php://stderr', 'level' => \Monolog\Level::Info],
        ]);

        $cfg->set('auth.defaults.guard', 'api');
        $cfg->set('auth.guards.api', ['driver' => 'live', 'provider' => 'users']);
        // Read by the user's createToken() to name the provider; never resolved as a guard.
        $cfg->set('auth.guards.passport_stand_in', ['driver' => 'passport', 'provider' => 'users']);
        $cfg->set('auth.providers.users', ['driver' => 'eloquent', 'model' => \ClarionApp\Backend\Models\User::class]);

        $cfg->set('llm-client.memory.embedding.dimension', 8);
        $cfg->set('llm-client.run_trace.enabled', true);
        $cfg->set('llm-client.resume.enabled', true);

        foreach (($live['config'] ?? []) as $key => $value) {
            $cfg->set($key, $value);
        }
    }

    public static function assertRunCreatedDatabase(string $expected): void
    {
        try {
            $actual = DB::selectOne('select database() as name')->name ?? null;
        } catch (\Throwable) {
            $actual = null;
        }

        if ($expected === '' || $actual !== $expected) {
            fwrite(STDERR, "live installation refused: not the run-created database\n");
            exit(self::REFUSED_EXIT_CODE);
        }
    }
}
