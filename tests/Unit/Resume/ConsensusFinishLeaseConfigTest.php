<?php

namespace Tests\Unit\Resume;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * llm-client.resume.consensus_finish_lease_seconds: the length of a
 * consensus finisher's lease. It defaults to the detection window, and
 * its own environment variable overrides it.
 */
class ConsensusFinishLeaseConfigTest extends TestCase
{
    private const ENV = 'LLM_CLIENT_RESUME_CONSENSUS_FINISH_LEASE_SECONDS';

    private const WINDOW_ENV = 'LLM_CLIENT_RESUME_DETECTION_WINDOW_SECONDS';

    /** @return array<string, mixed> the config file evaluated with the given environment */
    private function freshConfig(array $env): array
    {
        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = getenv($name);
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }

        try {
            return require dirname(__DIR__, 3).'/config/llm-client.php';
        } finally {
            foreach ($env as $name => $value) {
                unset($_ENV[$name], $_SERVER[$name]);
                $previous[$name] === false ? putenv($name) : putenv("{$name}={$previous[$name]}");
            }
        }
    }

    #[Test]
    public function the_key_exists_and_defaults_to_the_detection_window(): void
    {
        $resume = config('llm-client.resume');

        $this->assertArrayHasKey('consensus_finish_lease_seconds', $resume);
        $this->assertSame($resume['detection_window_seconds'], $resume['consensus_finish_lease_seconds']);
        $this->assertIsInt($resume['consensus_finish_lease_seconds']);
    }

    #[Test]
    public function the_default_follows_a_changed_detection_window(): void
    {
        $fresh = $this->freshConfig([self::WINDOW_ENV => '120']);

        $this->assertArrayHasKey('consensus_finish_lease_seconds', $fresh['resume']);
        $this->assertSame(120, $fresh['resume']['detection_window_seconds']);
        $this->assertSame(120, $fresh['resume']['consensus_finish_lease_seconds']);
    }

    #[Test]
    public function its_environment_name_overrides_it(): void
    {
        $fresh = $this->freshConfig([self::ENV => '45']);

        $this->assertArrayHasKey('consensus_finish_lease_seconds', $fresh['resume']);
        $this->assertSame(45, $fresh['resume']['consensus_finish_lease_seconds']);
        $this->assertSame(300, $fresh['resume']['detection_window_seconds'], 'the detection window is unaffected');
    }
}
