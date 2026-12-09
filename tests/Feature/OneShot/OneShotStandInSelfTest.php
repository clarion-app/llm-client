<?php

namespace Tests\Feature\OneShot;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixtures\OneShotStandIn\OneShotStandIn;

/**
 * Proof that the stand-in model server behaves as the one-shot journeys
 * assume: every scenario answers as described over a real HTTP request, every
 * request is logged on arrival, and stopping it leaves no process behind.
 */
class OneShotStandInSelfTest extends TestCase
{
    private OneShotStandIn $standIn;

    private Client $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->standIn = (new OneShotStandIn())->start();
        $this->http = new Client(['http_errors' => false, 'allow_redirects' => false, 'timeout' => 10]);
    }

    protected function tearDown(): void
    {
        $this->standIn->stop();
        parent::tearDown();
    }

    private function postOpenAi(array $body, array $headers = []): ResponseInterface
    {
        return $this->http->post($this->standIn->url().'/v1/chat/completions', [
            'headers' => $headers + ['Authorization' => 'Bearer sk-test-SECRET-123'],
            'json' => $body,
        ]);
    }

    private function postAnthropic(array $body, array $headers = []): ResponseInterface
    {
        return $this->http->post($this->standIn->url().'/v1/messages', [
            'headers' => $headers + ['x-api-key' => 'sk-ant-SECRET-456', 'anthropic-version' => '2023-06-01'],
            'json' => $body,
        ]);
    }

    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($decoded, 'the answer is JSON: '.$response->getBody());

        return $decoded;
    }

    #[Test]
    public function an_openai_request_gets_text_with_full_usage_and_is_logged(): void
    {
        $this->standIn->scenario(['answer' => 'text', 'text' => 'A tidy summary.', 'input_tokens' => 120, 'output_tokens' => 30]);
        $messages = [['role' => 'system', 'content' => 'Be brief.'], ['role' => 'user', 'content' => 'Summarise this.']];

        $response = $this->postOpenAi(['model' => 'model-m', 'messages' => $messages, 'stream' => false]);

        $this->assertSame(200, $response->getStatusCode());
        $answer = $this->json($response);
        $this->assertSame('A tidy summary.', $answer['choices'][0]['message']['content']);
        $this->assertSame('model-m', $answer['model']);
        $this->assertSame(['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150], $answer['usage']);

        $requests = $this->standIn->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('/v1/chat/completions', $requests[0]['path']);
        $this->assertSame('model-m', $requests[0]['model']);
        $this->assertFalse($requests[0]['has_tools']);
        $this->assertTrue($requests[0]['stream_present']);
        $this->assertFalse($requests[0]['stream']);
        $this->assertSame($messages, $requests[0]['messages']);
        $this->assertNull($requests[0]['system']);
        $this->assertSame('Bearer sk-test-SECRET-123', $requests[0]['authorization']);
        $this->assertNull($requests[0]['x_api_key']);
        $this->assertSame('127.0.0.1:'.$this->standIn->port(), $requests[0]['host']);
        $this->assertGreaterThan(0, $requests[0]['body_length']);
    }

    #[Test]
    public function an_anthropic_request_gets_text_with_full_usage_and_is_logged(): void
    {
        $this->standIn->scenario(['answer' => 'text', 'text' => 'Short answer.', 'input_tokens' => 7, 'output_tokens' => 3]);
        $messages = [['role' => 'user', 'content' => 'Question?']];

        $response = $this->postAnthropic(['model' => 'claude-x', 'system' => 'Be brief.', 'messages' => $messages, 'tools' => [], 'max_tokens' => 10]);

        $answer = $this->json($response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([['type' => 'text', 'text' => 'Short answer.']], $answer['content']);
        $this->assertSame(['input_tokens' => 7, 'output_tokens' => 3], $answer['usage']);
        $this->assertSame('claude-x', $answer['model']);

        $requests = $this->standIn->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('/v1/messages', $requests[0]['path']);
        $this->assertSame('Be brief.', $requests[0]['system']);
        $this->assertSame($messages, $requests[0]['messages']);
        $this->assertTrue($requests[0]['has_tools'], 'an empty tools key still counts as present');
        $this->assertFalse($requests[0]['stream_present']);
        $this->assertSame('sk-ant-SECRET-456', $requests[0]['x_api_key']);
        $this->assertNull($requests[0]['authorization']);
    }

    public static function usageModes(): array
    {
        return [
            'openai input only' => ['openai', 'input', ['prompt_tokens' => 120]],
            'openai output only' => ['openai', 'output', ['completion_tokens' => 30]],
            'openai none' => ['openai', 'none', null],
            'anthropic input only' => ['anthropic', 'input', ['input_tokens' => 120]],
            'anthropic output only' => ['anthropic', 'output', ['output_tokens' => 30]],
            'anthropic none' => ['anthropic', 'none', null],
        ];
    }

    #[Test]
    #[DataProvider('usageModes')]
    public function usage_can_be_partial_or_missing(string $dialect, string $usage, ?array $expected): void
    {
        $this->standIn->scenario(['answer' => 'text', 'text' => 'Hi.', 'usage' => $usage]);

        $response = $dialect === 'openai'
            ? $this->postOpenAi(['model' => 'm', 'messages' => []])
            : $this->postAnthropic(['model' => 'm', 'messages' => []]);

        $answer = $this->json($response);
        if ($expected === null) {
            $this->assertArrayNotHasKey('usage', $answer);
        } else {
            $this->assertSame($expected, $answer['usage']);
        }
    }

    #[Test]
    public function the_reported_model_can_differ_from_the_requested_one(): void
    {
        $this->standIn->scenario(['answer' => 'text', 'model' => 'some-other-model']);

        $this->assertSame('some-other-model', $this->json($this->postOpenAi(['model' => 'asked-for']))['model']);
        $this->assertSame('some-other-model', $this->json($this->postAnthropic(['model' => 'asked-for']))['model']);
        $this->assertSame(['asked-for', 'asked-for'], array_column($this->standIn->requests(), 'model'));
    }

    #[Test]
    public function an_error_status_echoes_the_received_key_and_host_padded_to_a_long_body(): void
    {
        $this->standIn->scenario(['answer' => 'status', 'status' => 500, 'pad' => 5000]);

        $response = $this->postOpenAi(['model' => 'm']);

        $this->assertSame(500, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('sk-test-SECRET-123', $body);
        $this->assertStringContainsString('127.0.0.1:'.$this->standIn->port(), $body);
        $this->assertGreaterThan(5000, strlen($body));

        $this->standIn->scenario(['answer' => 'status', 'status' => 401]);
        $response = $this->postAnthropic(['model' => 'm']);
        $this->assertSame(401, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('sk-ant-SECRET-456', $body);
        $this->assertLessThan(500, strlen($body));

        $this->assertCount(2, $this->standIn->requests());
    }

    #[Test]
    public function a_slow_answer_is_logged_before_the_sleep(): void
    {
        $this->standIn->scenario(['answer' => 'text', 'sleep' => 3]);
        $client = new Client(['http_errors' => false, 'timeout' => 1]);

        $started = microtime(true);
        try {
            $client->post($this->standIn->url().'/v1/chat/completions', ['json' => ['model' => 'slow']]);
            $this->fail('the request should have timed out');
        } catch (ConnectException $e) {
            // The client gave up while the stand-in slept.
        }
        $this->assertLessThan(2.5, microtime(true) - $started);

        $requests = $this->standIn->requests();
        $this->assertCount(1, $requests, 'the request is on record although no answer was sent yet');
        $this->assertSame('slow', $requests[0]['model']);
    }

    public static function unusableAnswers(): array
    {
        return [
            'openai empty content' => ['openai', 'empty_content'],
            'openai whitespace content' => ['openai', 'whitespace_content'],
            'openai no choices' => ['openai', 'no_choices'],
            'openai tool calls only' => ['openai', 'tool_calls_only'],
            'openai not json' => ['openai', 'not_json'],
            'anthropic empty content' => ['anthropic', 'empty_content'],
            'anthropic whitespace content' => ['anthropic', 'whitespace_content'],
            'anthropic no content' => ['anthropic', 'no_choices'],
            'anthropic tool use only' => ['anthropic', 'tool_calls_only'],
            'anthropic not json' => ['anthropic', 'not_json'],
        ];
    }

    #[Test]
    #[DataProvider('unusableAnswers')]
    public function an_unusable_answer_is_served_as_described(string $dialect, string $answer): void
    {
        $this->standIn->scenario(['answer' => $answer]);

        $response = $dialect === 'openai'
            ? $this->postOpenAi(['model' => 'm', 'messages' => []])
            : $this->postAnthropic(['model' => 'm', 'messages' => []]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->standIn->requests());

        if ($answer === 'not_json') {
            $this->assertNull(json_decode((string) $response->getBody(), true));

            return;
        }

        $decoded = $this->json($response);
        $openAiContent = $decoded['choices'][0]['message']['content'] ?? null;
        $anthropicBlocks = $decoded['content'] ?? null;

        switch ($answer) {
            case 'empty_content':
                $dialect === 'openai'
                    ? $this->assertSame('', $openAiContent)
                    : $this->assertSame([['type' => 'text', 'text' => '']], $anthropicBlocks);
                break;
            case 'whitespace_content':
                $text = $dialect === 'openai' ? $openAiContent : $anthropicBlocks[0]['text'];
                $this->assertIsString($text);
                $this->assertNotSame('', $text);
                $this->assertSame('', trim($text));
                break;
            case 'no_choices':
                $this->assertArrayNotHasKey('choices', $decoded);
                $this->assertArrayNotHasKey('content', $decoded);
                break;
            case 'tool_calls_only':
                if ($dialect === 'openai') {
                    $this->assertNull($openAiContent);
                    $this->assertNotEmpty($decoded['choices'][0]['message']['tool_calls']);
                } else {
                    $this->assertSame(['tool_use'], array_column($anthropicBlocks, 'type'));
                }
                break;
        }
    }

    #[Test]
    public function a_redirect_points_at_the_given_location(): void
    {
        $this->standIn->scenario(['answer' => 'redirect', 'location' => 'http://127.0.0.1:9/v1/chat/completions']);

        $response = $this->postOpenAi(['model' => 'm']);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://127.0.0.1:9/v1/chat/completions', $response->getHeaderLine('Location'));
        $this->assertCount(1, $this->standIn->requests());
    }

    #[Test]
    public function any_method_other_than_post_is_refused_and_logged(): void
    {
        $get = $this->http->get($this->standIn->url().'/v1/chat/completions');
        $put = $this->http->put($this->standIn->url().'/v1/messages', ['json' => ['model' => 'm']]);

        $this->assertSame(405, $get->getStatusCode());
        $this->assertSame(405, $put->getStatusCode());
        $this->assertSame(['GET', 'PUT'], array_column($this->standIn->requests(), 'method'));
    }

    #[Test]
    public function a_changed_scenario_applies_to_the_next_request(): void
    {
        $this->standIn->scenario(['answer' => 'text', 'text' => 'first']);
        $first = $this->json($this->postOpenAi(['model' => 'm']));
        $this->standIn->scenario(['answer' => 'status', 'status' => 500]);
        $second = $this->postOpenAi(['model' => 'm']);

        $this->assertSame('first', $first['choices'][0]['message']['content']);
        $this->assertSame(500, $second->getStatusCode());
    }

    #[Test]
    public function stopping_leaves_no_server_process_and_the_port_refuses(): void
    {
        $pid = $this->standIn->pid();
        $port = $this->standIn->port();
        $this->assertNotNull($pid);
        $this->assertDirectoryExists('/proc/'.$pid, 'the server runs before stop()');
        $this->assertSame(1, $this->serverProcessesOn($port), 'exactly one php -S process serves the port');

        $this->standIn->stop();

        $this->assertDirectoryDoesNotExist('/proc/'.$pid);
        $this->assertSame(0, $this->serverProcessesOn($port));
        $this->assertFalse(@fsockopen('127.0.0.1', $port, $errno, $error, 1.0), 'the port refuses connections after stop()');
        $this->assertSame([], $this->standIn->requests());
    }

    #[Test]
    public function a_free_port_refuses_connections(): void
    {
        $port = OneShotStandIn::freePort();

        $this->assertFalse(@fsockopen('127.0.0.1', $port, $errno, $error, 1.0));

        $this->expectException(ConnectException::class);
        (new Client(['timeout' => 2]))->post('http://127.0.0.1:'.$port.'/v1/chat/completions', ['json' => ['model' => 'm']]);
    }

    /** How many live processes run `php -S` bound to the given port. */
    private function serverProcessesOn(int $port): int
    {
        $count = 0;
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmdline = @file_get_contents($file);
            if ($cmdline === false || $cmdline === '') {
                continue;
            }
            $args = explode("\0", rtrim($cmdline, "\0"));
            $s = array_search('-S', $args, true);
            if ($s !== false && ($args[$s + 1] ?? '') === '127.0.0.1:'.$port) {
                $count++;
            }
        }

        return $count;
    }
}
