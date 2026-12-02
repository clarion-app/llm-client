<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\LlmClientServiceProvider;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The llm-client.progress configuration block: every key with its default,
 * the environment variable that overrides it, and the one boot warning when
 * the silence threshold could never fire before resume detection acts.
 */
class ProgressConfigTest extends TestCase
{
    private const DEFAULTS = [
        'enabled' => true,
        'quiet_period_seconds' => 60,
        'edit_interval_seconds' => 60,
        'append_interval_seconds' => 900,
        'liveness_interval_seconds' => 30,
        'silence_threshold_seconds' => 180,
        'recent_end_hours' => 24,
        'claim_seconds' => 60,
        'edit_failures_before_append' => 3,
        'max_summary_chars' => 1000,
        'queue' => 'default',
    ];

    /** key => [env name, raw value, expected typed value] */
    public static function envOverrides(): array
    {
        return [
            'enabled' => ['enabled', 'LLM_CLIENT_PROGRESS_ENABLED', 'false', false],
            'quiet_period_seconds' => ['quiet_period_seconds', 'LLM_CLIENT_PROGRESS_QUIET_SECONDS', '75', 75],
            'edit_interval_seconds' => ['edit_interval_seconds', 'LLM_CLIENT_PROGRESS_EDIT_INTERVAL_SECONDS', '120', 120],
            'append_interval_seconds' => ['append_interval_seconds', 'LLM_CLIENT_PROGRESS_APPEND_INTERVAL_SECONDS', '1800', 1800],
            'liveness_interval_seconds' => ['liveness_interval_seconds', 'LLM_CLIENT_PROGRESS_LIVENESS_SECONDS', '15', 15],
            'silence_threshold_seconds' => ['silence_threshold_seconds', 'LLM_CLIENT_PROGRESS_SILENCE_SECONDS', '240', 240],
            'queue' => ['queue', 'LLM_CLIENT_PROGRESS_QUEUE', 'progress', 'progress'],
        ];
    }

    #[Test]
    public function every_key_exists_with_its_default(): void
    {
        $progress = config('llm-client.progress');

        $this->assertIsArray($progress, 'the llm-client.progress block exists');
        foreach (self::DEFAULTS as $key => $default) {
            $this->assertArrayHasKey($key, $progress, "progress.{$key} exists");
            $this->assertSame($default, $progress[$key], "progress.{$key} default");
        }
        $this->assertEqualsCanonicalizing(array_keys(self::DEFAULTS), array_keys($progress), 'no undocumented keys');
    }

    #[Test]
    #[DataProvider('envOverrides')]
    public function each_environment_name_overrides_its_key(string $key, string $env, string $raw, mixed $expected): void
    {
        $previous = getenv($env);
        putenv("{$env}={$raw}");
        $_ENV[$env] = $raw;
        $_SERVER[$env] = $raw;

        try {
            $fresh = require dirname(__DIR__, 3).'/config/llm-client.php';
        } finally {
            unset($_ENV[$env], $_SERVER[$env]);
            $previous === false ? putenv($env) : putenv("{$env}={$previous}");
        }

        $this->assertArrayHasKey('progress', $fresh, 'the config file defines the progress block');
        $this->assertSame($expected, $fresh['progress'][$key], "{$env} overrides progress.{$key}");
    }

    public function useCapturingLog($app): void
    {
        $app['config']->set('logging.default', 'capture');
        $app['config']->set('logging.channels.capture', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ]);
    }

    public function silenceAtTheDetectionWindow($app): void
    {
        $this->useCapturingLog($app);
        $app['config']->set('llm-client.progress.silence_threshold_seconds', 300);
        $app['config']->set('llm-client.resume.detection_window_seconds', 300);
    }

    public function silenceBelowTheDetectionWindow($app): void
    {
        $this->useCapturingLog($app);
        $app['config']->set('llm-client.progress.silence_threshold_seconds', 180);
        $app['config']->set('llm-client.resume.detection_window_seconds', 300);
    }

    private function silenceWarnings(): array
    {
        // The log manager builds the handler itself (it always passes a level
        // to the constructor), so the records are read back from the channel
        // the boot warning was written to.
        $handlers = array_filter(
            Log::channel('capture')->getLogger()->getHandlers(),
            fn ($handler) => $handler instanceof TestHandler
        );
        $this->assertNotEmpty($handlers, 'the capturing log was installed');
        $records = array_merge(...array_map(fn (TestHandler $handler) => $handler->getRecords(), array_values($handlers)));

        return array_values(array_filter(
            $records,
            fn ($record) => $record->level->value >= Logger::WARNING && preg_match('/silence|progress/i', (string) $record->message) === 1
        ));
    }

    #[Test]
    #[DefineEnvironment('silenceAtTheDetectionWindow')]
    public function boot_logs_one_warning_when_the_silence_threshold_reaches_the_detection_window(): void
    {
        $this->assertCount(1, $this->silenceWarnings());
    }

    #[Test]
    #[DefineEnvironment('silenceBelowTheDetectionWindow')]
    public function boot_logs_no_warning_when_the_silence_threshold_is_below_the_detection_window(): void
    {
        $this->assertCount(0, $this->silenceWarnings());
        $this->assertSame(180, config('llm-client.progress.silence_threshold_seconds'));
        $this->assertTrue($this->app->providerIsLoaded(LlmClientServiceProvider::class));
    }
}
