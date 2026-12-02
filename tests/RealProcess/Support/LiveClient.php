<?php

namespace Tests\RealProcess\Support;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

/**
 * A real HTTP client to the live web front, authenticated as a live user with
 * a live token. Each method maps to a route the package already has.
 */
final class LiveClient
{
    private const PREFIX = '/api/clarion-app/llm-client';

    private Client $http;

    private string $webUrl;

    public function __construct(string $webUrl, private readonly string $token, float $timeoutSeconds = 120)
    {
        $this->webUrl = rtrim($webUrl, '/');
        $this->http = new Client([
            'base_uri' => rtrim($webUrl, '/') . self::PREFIX . '/',
            'http_errors' => false,
            'timeout' => $timeoutSeconds,
            'headers' => ['Authorization' => 'Bearer ' . $this->token, 'Accept' => 'application/json'],
        ]);
    }

    /** Start a task: `POST message`, answered by the streamed path. @param array<string, mixed> $extra */
    public function startTask(string $conversationId, string $content, array $extra = []): ResponseInterface
    {
        return $this->http->post('message', ['json' => ['conversation_id' => $conversationId, 'content' => $content] + $extra]);
    }

    /** `POST agent`, answered synchronously. @param array<string, mixed> $extra */
    public function askAgent(string $message, ?string $conversationId = null, array $extra = []): ResponseInterface
    {
        $body = ['message' => $message] + $extra;
        if ($conversationId !== null) {
            $body['conversation_id'] = $conversationId;
        }

        return $this->http->post('agent', ['json' => $body]);
    }

    /** `POST question/{id}/answer`: either choice numbers or the user's own words. @param list<int>|null $selected */
    public function answer(string $questionId, ?array $selected = null, ?string $text = null): ResponseInterface
    {
        $body = $selected !== null ? ['selected' => $selected] : ['text' => (string) $text];

        return $this->http->post("question/{$questionId}/answer", ['json' => $body]);
    }

    /** `POST conversation/{id}/end` */
    public function end(string $conversationId): ResponseInterface
    {
        return $this->http->post("conversation/{$conversationId}/end");
    }

    /** `GET agent-runs/{id}/progress` */
    public function progress(string $runId): ResponseInterface
    {
        return $this->http->get("agent-runs/{$runId}/progress");
    }

    /** `POST consensus-requests` (multi-opinion). @param array<string, mixed> $extra */
    public function consensus(string $question, ?string $conversationId = null, array $extra = []): ResponseInterface
    {
        $body = ['question' => $question] + $extra;
        if ($conversationId !== null) {
            $body['conversation_id'] = $conversationId;
        }

        return $this->http->post('consensus-requests', ['json' => $body]);
    }

    /**
     * `POST consensus-requests` sent without waiting for the answer: the request is written to an open
     * socket and the socket returned, so a situation can act on the installation while the web front is
     * still inside the request (and kill it). Close the socket with `fclose()`.
     *
     * @return resource
     */
    public function consensusDetached(string $question, string $conversationId)
    {
        return $this->postDetached('consensus-requests', ['question' => $question, 'conversation_id' => $conversationId]);
    }

    /**
     * `POST agent` (the synchronous path, the one that delegates to helpers) sent without waiting for
     * the answer. Close the socket with `fclose()` when done.
     *
     * @return resource
     */
    public function askAgentDetached(string $message, string $conversationId)
    {
        return $this->postDetached('agent', ['message' => $message, 'conversation_id' => $conversationId]);
    }

    /**
     * @param array<string, mixed> $body
     * @return resource
     */
    private function postDetached(string $path, array $body)
    {
        $parts = parse_url($this->webUrl);
        $socket = stream_socket_client('tcp://' . $parts['host'] . ':' . $parts['port'], $errno, $error, 10);
        if ($socket === false) {
            throw new \RuntimeException("could not connect to the web front: {$error}");
        }
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        fwrite($socket, 'POST ' . self::PREFIX . "/{$path} HTTP/1.1\r\n"
            . "Host: {$parts['host']}:{$parts['port']}\r\n"
            . "Authorization: Bearer {$this->token}\r\n"
            . "Accept: application/json\r\nContent-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($json) . "\r\nConnection: close\r\n\r\n" . $json);

        return $socket;
    }

    /** `PATCH conversation/{id}/task-budget`. @param array<string, mixed> $ceilings max_steps and/or max_spend */
    public function budget(string $conversationId, array $ceilings): ResponseInterface
    {
        return $this->http->patch("conversation/{$conversationId}/task-budget", ['json' => $ceilings]);
    }

    /** Decode a response body as JSON. @return array<string, mixed> */
    public static function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
