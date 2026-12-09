<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * The shape of the one request a one-shot ask sends: the instructions travel
 * as the system prompt in the server's own dialect, the text as the single
 * user message, with no history; empty instructions send no system prompt at
 * all.
 */
class OneShotAnthropicShapeJourneyTest extends TestCase
{
    use OneShotJourney;

    private function assertAnswered(OneShotResult $result): void
    {
        $this->assertTrue(
            $result->succeeded(),
            'the one-shot request failed: '.($result->failureKind?->name ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('OK', $result->text);
    }

    /** @return array<string, mixed> the single request S received */
    private function onlyRequestToNamedServer(): array
    {
        $requests = $this->namedStandIn->requests();
        $this->assertCount(
            1,
            $requests,
            'S should receive exactly one request: '.json_encode($requests, JSON_UNESCAPED_SLASHES),
        );

        return $requests[0];
    }

    #[Test]
    public function an_anthropic_server_receives_the_instructions_as_system_and_the_text_as_the_only_user_message(): void
    {
        $this->useNamedServerType(ProviderType::Anthropic);
        $this->namedStandIn->scenario(['answer' => 'text', 'text' => 'OK']);

        $result = $this->oneShot()->ask($this->request());

        $this->assertAnswered($result);
        $sent = $this->onlyRequestToNamedServer();
        $this->assertSame('POST', $sent['method']);
        $this->assertSame('/v1/messages', $sent['path']);
        $this->assertSame(self::ONE_SHOT_MODEL, $sent['model']);
        $this->assertSame(self::ONE_SHOT_INSTRUCTIONS, $sent['system']);
        $this->assertSame(
            [['role' => 'user', 'content' => self::ONE_SHOT_TEXT]],
            $sent['messages'],
        );
        $this->assertFalse($sent['has_tools']);
        $this->assertSame(self::ONE_SHOT_TOKEN, $sent['x_api_key']);
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function an_anthropic_server_receives_no_system_field_when_the_instructions_are_empty(): void
    {
        $this->useNamedServerType(ProviderType::Anthropic);
        $this->namedStandIn->scenario(['answer' => 'text', 'text' => 'OK']);

        $result = $this->oneShot()->ask($this->request(instructions: ''));

        $this->assertAnswered($result);
        $sent = $this->onlyRequestToNamedServer();
        $this->assertSame('/v1/messages', $sent['path']);
        $this->assertNull($sent['system'], 'no system field should be sent for empty instructions');
        $this->assertSame(
            [['role' => 'user', 'content' => self::ONE_SHOT_TEXT]],
            $sent['messages'],
        );
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function an_openai_server_receives_no_system_message_when_the_instructions_are_empty(): void
    {
        $this->useNamedServerType(ProviderType::OpenAI);
        $this->namedStandIn->scenario(['answer' => 'text', 'text' => 'OK']);

        $result = $this->oneShot()->ask($this->request(instructions: ''));

        $this->assertAnswered($result);
        $sent = $this->onlyRequestToNamedServer();
        $this->assertSame('/v1/chat/completions', $sent['path']);
        $this->assertSame(self::ONE_SHOT_MODEL, $sent['model']);
        $this->assertNull($sent['system']);
        $this->assertSame(
            [['role' => 'user', 'content' => self::ONE_SHOT_TEXT]],
            $sent['messages'],
        );
        $this->assertDecoyUntouched();
    }
}
