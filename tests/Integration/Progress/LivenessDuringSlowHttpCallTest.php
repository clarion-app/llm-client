<?php

namespace Tests\Integration\Progress;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\ActionLiveness;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\LlmClient\Services\McpToolRegistry;
use ClarionApp\LlmClient\Services\RunLease;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\GeneratorConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Support\SeedsRunProgress;
use Tests\TestCase;

/**
 * The sign of life during a real blocked HTTP transfer (spec FR-027(c)).
 *
 * A real `php -S` process answers after 2.5 seconds; the liveness interval is
 * one second. The tool call and the model call each go through their real
 * HTTP client to that process, and the sign of life is written by the real
 * curl progress callback while the transfer is still blocked, not before or
 * after it.
 *
 * The server stamps its own clock when a request arrives and when it starts
 * to answer, so "during" is measured against a clock the code under test
 * does not control.
 */
class LivenessDuringSlowHttpCallTest extends TestCase
{
    use SeedsRunProgress;

    private const SLOW_SECONDS = 2.5;

    private ?Process $server = null;

    private string $workDir = '';

    private string $log = '';

    private int $port = 0;

    /** @var array<string, string|false|null> */
    private array $savedUrl = [];

    /** @var list<float> when each write of last_alive_at ran */
    private array $stampTimes = [];

    private string $userId = '';

    private bool $failBeats = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'llm-client.run_trace.enabled' => true,
            'llm-client.resume.enabled' => true,
            'llm-client.progress.liveness_interval_seconds' => 1,
            'llm-client.confirm_methods' => [],
            'llm-client.api_denylist' => [],
        ]);

        $this->startSlowServer();

        $user = User::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test User',
            'email' => 'liveness@example.com',
            'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
        ]);
        $this->userId = (string) $user->id;

        DB::listen(function ($query) {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update "agent_runs"') && str_contains($query->sql, '"last_alive_at"')) {
                $this->stampTimes[] = microtime(true);
            }
        });
    }

    protected function tearDown(): void
    {
        $this->failBeats = false;
        if ($this->server !== null && $this->server->isRunning()) {
            $this->server->stop(1);
        }
        foreach (['APP_URL'] as $key) {
            $this->restore($key);
        }
        foreach ([$this->log, $this->workDir.'/router.php'] as $file) {
            if ($file !== '' && is_file($file)) {
                @unlink($file);
            }
        }
        if ($this->workDir !== '' && is_dir($this->workDir)) {
            @rmdir($this->workDir);
        }
        $this->clearProgressTables();

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // The slow server
    // ---------------------------------------------------------------

    private function startSlowServer(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($probe, "a free port: {$errstr}");
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->workDir = sys_get_temp_dir().'/liveness-slow-'.Str::random(10);
        mkdir($this->workDir);
        $this->log = $this->workDir.'/requests.log';
        $router = $this->workDir.'/router.php';
        file_put_contents($router, <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$log = getenv('LIVENESS_ROUTER_LOG');
file_put_contents($log, "arrived\t".microtime(true)."\t{$path}\n", FILE_APPEND);
usleep(2500000);
file_put_contents($log, "answering\t".microtime(true)."\t{$path}\n", FILE_APPEND);
header('Content-Type: application/json');
if (str_ends_with($path, '/chat/completions')) {
    echo json_encode([
        'id' => 'chatcmpl-slow',
        'object' => 'chat.completion',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'The slow model answered.'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
    ]);
} else {
    echo json_encode(['slow' => 'body from the slow server']);
}
PHP);

        $this->server = new Process(['php', '-S', "127.0.0.1:{$this->port}", $router], $this->workDir, ['LIVENESS_ROUTER_LOG' => $this->log]);
        $this->server->start();

        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50000);
        }
        $this->fail('the slow server did not start: '.$this->server->getErrorOutput());
    }

    /** Point APP_URL (read through env() by the executor) at the slow server. */
    private function pointAppUrlAtServer(): void
    {
        $this->savedUrl = ['putenv' => getenv('APP_URL'), 'env' => $_ENV['APP_URL'] ?? null, 'server' => $_SERVER['APP_URL'] ?? null];
        $url = "http://127.0.0.1:{$this->port}";
        putenv("APP_URL={$url}");
        $_ENV['APP_URL'] = $url;
        $_SERVER['APP_URL'] = $url;
    }

    private function restore(string $key): void
    {
        if ($this->savedUrl === []) {
            return;
        }
        $this->savedUrl['putenv'] === false ? putenv($key) : putenv("{$key}={$this->savedUrl['putenv']}");
        $this->savedUrl['env'] === null ? $this->unsetKey($_ENV, $key) : $_ENV[$key] = $this->savedUrl['env'];
        $this->savedUrl['server'] === null ? $this->unsetKey($_SERVER, $key) : $_SERVER[$key] = $this->savedUrl['server'];
        $this->savedUrl = [];
    }

    private function unsetKey(array &$bag, string $key): void
    {
        unset($bag[$key]);
    }

    /** @return array{arrived: float, answering: float} the server's own clock for the one request to a path ending in $suffix */
    private function serverClock(string $suffix): array
    {
        $this->assertFileExists($this->log, 'the slow server saw a request');
        $clock = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES) as $line) {
            [$event, $at, $path] = explode("\t", $line);
            if (str_ends_with($path, $suffix)) {
                $clock[$event] = (float) $at;
            }
        }
        $this->assertArrayHasKey('arrived', $clock, "the server saw the request for {$suffix}");
        $this->assertArrayHasKey('answering', $clock, "the server answered the request for {$suffix}");

        return $clock;
    }

    /** Fail unless a sign of life was written strictly while the server was holding the request. */
    private function assertStampedWhileBlocked(array $clock): void
    {
        $during = array_filter($this->stampTimes, fn (float $at) => $at > $clock['arrived'] + 0.3 && $at < $clock['answering'] - 0.1);
        $this->assertNotEmpty(
            $during,
            sprintf(
                'last_alive_at was written while the server held the request (%.2f s window); writes at %s',
                $clock['answering'] - $clock['arrived'],
                json_encode(array_map(fn (float $at) => round($at - $clock['arrived'], 2), $this->stampTimes)),
            ),
        );
    }

    private function leasedRun(): string
    {
        return $this->seedRun($this->userId, [
            'lease_holder' => app(RunLease::class)->nonce(),
            'lease_expires_at' => $this->stamp(now()->addMinutes(10)->format('Y-m-d H:i:s.u')),
        ]);
    }

    private function executor(): McpToolExecutor
    {
        return new McpToolExecutor(app(McpToolRegistry::class), null, fn ($user) => 'test-token-'.$user->id);
    }

    private function mcpSession(): McpSession
    {
        return (new McpSession())->forceFill(['user_id' => $this->userId]);
    }

    // ---------------------------------------------------------------
    // Case 1 — a real tool call (M7)
    // ---------------------------------------------------------------

    #[Test]
    public function the_curl_progress_callback_stamps_the_run_during_a_real_tool_call(): void
    {
        $runId = $this->leasedRun();
        $this->pointAppUrlAtServer();
        $started = microtime(true);

        $result = app(ActionLiveness::class)->during($runId, fn () => $this->executor()->executeHttpCall('GET', '/slow/things', [], [], $this->mcpSession()));
        $finished = microtime(true);

        $this->assertGreaterThanOrEqual(self::SLOW_SECONDS - 0.2, $finished - $started, 'the call really was blocked for the server\'s delay');
        $this->assertFalse($result['isError'], 'the transfer completed: '.json_encode($result));
        $this->assertStringContainsString('body from the slow server', $result['content'][0]['text']);
        $this->assertStampedWhileBlocked($this->serverClock('/slow/things'));
        $this->assertNotNull(DB::table('agent_runs')->where('id', $runId)->value('last_alive_at'), 'the run carries the sign of life');
    }

    // ---------------------------------------------------------------
    // Case 2 — a failing beat never harms the transfer (M4)
    // ---------------------------------------------------------------

    #[Test]
    public function a_beat_that_throws_does_not_abort_the_transfer(): void
    {
        $runId = $this->leasedRun();
        $this->pointAppUrlAtServer();
        $attempts = 0;
        $this->failBeats = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$attempts) {
            if ($this->failBeats && str_starts_with(strtolower(ltrim($query)), 'update "agent_runs"')) {
                $attempts++;
                throw new \RuntimeException('the database refused the beat (scripted)');
            }
        });

        $result = app(ActionLiveness::class)->during($runId, fn () => $this->executor()->executeHttpCall('GET', '/slow/things', [], [], $this->mcpSession()));
        $this->failBeats = false;

        $this->assertGreaterThanOrEqual(1, $attempts, 'the progress callback did reach the database while the transfer was blocked');
        $this->assertFalse($result['isError'], 'the transfer was not aborted: '.json_encode($result));
        $this->assertStringContainsString('body from the slow server', $result['content'][0]['text'], 'the server\'s body came back');
        $this->assertNull(DB::table('agent_runs')->where('id', $runId)->value('last_alive_at'), 'and nothing was stamped');
    }

    // ---------------------------------------------------------------
    // Case 3 — a real model call through the sync loop (L2)
    // ---------------------------------------------------------------

    #[Test]
    public function a_real_provider_call_in_the_sync_loop_stamps_the_run_while_the_model_is_slow(): void
    {
        $this->app->instance(Generator::class, new class extends Generator
        {
            public function __construct()
            {
            }

            public function __invoke(?GeneratorConfig $config = null): array
            {
                return ['paths' => []];
            }
        });
        if (!Schema::hasTable('condensation_states')) {
            Schema::create('condensation_states', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('conversation_id')->unique();
                $table->unsignedInteger('consecutive_failures')->default(0);
                $table->timestamp('cooldown_until')->nullable();
                $table->timestamps();
            });
        }

        $server = Server::create([
            'id' => (string) Str::uuid(),
            'name' => 'Slow Server',
            'provider_type' => 'openai',
            'server_url' => "http://127.0.0.1:{$this->port}/v1/chat/completions",
            'token' => 'sk-test-token',
        ]);
        $conversation = Conversation::create([
            'id' => (string) Str::uuid(),
            'user_id' => $this->userId,
            'server_id' => $server->id,
            'model' => 'gpt-4',
            'title' => 'Slow model',
        ]);

        $result = $this->app->make(AgentLoopService::class)->run($conversation, 'Say something slowly.');

        $this->assertSame('completed', $result['status'], 'the loop got the slow model\'s answer: '.json_encode($result));
        $run = DB::table('agent_runs')->where('conversation_id', $conversation->id)->first();
        $this->assertNotNull($run, 'the run was recorded');
        $this->assertStampedWhileBlocked($this->serverClock('/chat/completions'));
    }
}
