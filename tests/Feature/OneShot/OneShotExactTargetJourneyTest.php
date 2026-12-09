<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * A one-shot request reaches exactly the named server with exactly the named
 * model, as one plain request (no tools, no streaming) carrying the
 * instructions and the text, and never the default or role-assigned server D.
 */
class OneShotExactTargetJourneyTest extends TestCase
{
    use OneShotJourney;

    public static function namedServerTypes(): array
    {
        return [
            'openai-typed S' => [ProviderType::OpenAI],
            'llama.cpp-typed S' => [ProviderType::LlamaCpp],
        ];
    }

    #[Test]
    #[DataProvider('namedServerTypes')]
    public function the_answer_comes_from_exactly_the_named_server_and_model(ProviderType $type): void
    {
        $this->useNamedServerType($type);
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'A tidy summary.',
            'input_tokens' => 120,
            'output_tokens' => 30,
        ]);

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the request failed: '.($result->failureKind?->name ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('A tidy summary.', $result->text);

        $requests = $this->namedStandIn->requests();
        $this->assertCount(1, $requests, 'S was not contacted exactly once');
        $sent = $requests[0];
        $this->assertSame('/v1/chat/completions', $sent['path']);
        $this->assertSame(self::ONE_SHOT_MODEL, $sent['model']);
        $this->assertFalse($sent['has_tools'], 'a tools key was sent');
        if ($sent['stream_present']) {
            $this->assertFalse($sent['stream'], 'the request asked for streaming');
        }
        $this->assertSame(
            [
                ['role' => 'system', 'content' => self::ONE_SHOT_INSTRUCTIONS],
                ['role' => 'user', 'content' => self::ONE_SHOT_TEXT],
            ],
            $sent['messages'],
        );

        $this->assertDecoyUntouched();
    }

    #[Test]
    #[DataProvider('namedServerTypes')]
    public function an_answer_with_surrounding_whitespace_is_returned_trimmed(ProviderType $type): void
    {
        $this->useNamedServerType($type);
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => "  \n A tidy summary.\n\t ",
            'input_tokens' => 120,
            'output_tokens' => 30,
        ]);

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the request failed: '.($result->failureKind?->name ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('A tidy summary.', $result->text);
        $this->assertCount(1, $this->namedStandIn->requests());
        $this->assertDecoyUntouched();
    }
}
