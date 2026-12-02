<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\Support\RecordableReason;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The one place a failure reason is made safe to store, show to a model or
 * hand to a user: bot tokens removed, text cut to the column's length.
 *
 * The input text is produced by the real failure path. A real Guzzle client
 * whose base_uri carries a Telegram bot token receives a real Telegram 400
 * body, and the exception's own message embeds the request URL, and with it
 * the token. Nothing here is a hand-written error string.
 */
class RecordableReasonTest extends TestCase
{
    private const TOKEN = '123456:ABC-secret_token';

    private function realFailureMessage(): string
    {
        $mock = new MockHandler([
            new Response(400, ['Content-Type' => 'application/json'], json_encode([
                'ok' => false,
                'error_code' => 400,
                'description' => 'Bad Request: message to edit not found',
            ])),
        ]);
        $client = new Client([
            'base_uri' => 'https://api.telegram.org/bot'.self::TOKEN.'/',
            'handler' => HandlerStack::create($mock),
        ]);

        try {
            $client->post('editMessageText', ['json' => ['chat_id' => 1, 'message_id' => 2, 'text' => 'x']]);
        } catch (RequestException $e) {
            return $e->getMessage();
        }

        $this->fail('the real client must raise for a 400 response');
    }

    #[Test]
    public function the_fixture_really_carries_the_token(): void
    {
        $this->assertStringContainsString(self::TOKEN, $this->realFailureMessage(), 'precondition: the failure text embeds the token');
    }

    #[Test]
    public function the_token_is_removed_from_a_real_request_exception_message_in_url_form(): void
    {
        $reason = RecordableReason::of(RequestException::class.': '.$this->realFailureMessage());

        $this->assertStringNotContainsString('ABC-secret_token', $reason);
        $this->assertStringNotContainsString(self::TOKEN, $reason);
        $this->assertStringContainsString('message to edit not found', $reason, 'the useful part of the failure survives');
    }

    #[Test]
    public function the_token_is_removed_when_it_stands_on_its_own(): void
    {
        $token = '987654321:'.str_repeat('Ab_-9', 8);
        $reason = RecordableReason::of("Telegram rejected the call made with {$token} for this chat");

        $this->assertStringNotContainsString($token, $reason);
        $this->assertStringNotContainsString('Ab_-9Ab_-9', $reason);
        $this->assertStringContainsString('Telegram rejected the call made with', $reason);
    }

    #[Test]
    public function the_output_is_at_most_512_characters_and_the_cut_is_multibyte_safe(): void
    {
        $long = str_repeat('é界', 1500);

        $reason = RecordableReason::of($long);

        $this->assertLessThanOrEqual(512, mb_strlen($reason));
        $this->assertTrue(mb_check_encoding($reason, 'UTF-8'), 'no character is split');
        $this->assertSame(mb_substr($long, 0, 100), mb_substr($reason, 0, 100), 'the leading text is kept');
        $this->assertLessThanOrEqual(512 * 4, strlen($reason));
    }

    #[Test]
    public function a_long_failure_with_a_token_loses_the_token_and_is_still_cut(): void
    {
        $reason = RecordableReason::of($this->realFailureMessage().str_repeat('界', 800));

        $this->assertStringNotContainsString('ABC-secret_token', $reason);
        $this->assertLessThanOrEqual(512, mb_strlen($reason));
        $this->assertTrue(mb_check_encoding($reason, 'UTF-8'));
    }

    #[Test]
    public function a_reason_without_a_token_is_unchanged_apart_from_the_cut(): void
    {
        $plain = 'Bad Request: message is not modified';
        $this->assertSame($plain, RecordableReason::of($plain));

        $exact = str_repeat('x', 512);
        $this->assertSame($exact, RecordableReason::of($exact), 'a reason exactly at the limit is not cut');

        $this->assertSame('', RecordableReason::of(''));
    }
}
