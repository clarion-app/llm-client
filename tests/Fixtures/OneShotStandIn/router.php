<?php

/*
 * Router of the one-shot stand-in model server, run under `php -S` by
 * Tests\Fixtures\OneShotStandIn\OneShotStandIn.
 *
 * Every request is appended to the JSONL log on arrival, before any sleep, so
 * a caller that gives up on a slow answer still leaves its request on record.
 * The answer comes from the scenario file the control class writes; it is
 * read on every request, so a test can change it between requests.
 */

$dir = getenv('ONESHOT_STANDIN_DIR');
$logPath = $dir.'/requests.jsonl';
$scenarioPath = $dir.'/scenario.json';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
$body = is_array($body) ? $body : [];

$headers = [];
foreach (getallheaders() as $name => $value) {
    $headers[strtolower($name)] = $value;
}

$entry = [
    'at' => microtime(true),
    'method' => $method,
    'path' => $path,
    'model' => $body['model'] ?? null,
    'has_tools' => array_key_exists('tools', $body),
    'stream_present' => array_key_exists('stream', $body),
    'stream' => $body['stream'] ?? null,
    'messages' => $body['messages'] ?? null,
    'system' => $body['system'] ?? null,
    'authorization' => $headers['authorization'] ?? null,
    'x_api_key' => $headers['x-api-key'] ?? null,
    'host' => $headers['host'] ?? null,
    'body_length' => strlen($raw),
];
file_put_contents($logPath, json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);

if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'method not allowed']]);

    return true;
}

$anthropic = $path === '/v1/messages';
if (!$anthropic && $path !== '/v1/chat/completions') {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'not found']]);

    return true;
}

$scenario = is_file($scenarioPath) ? json_decode((string) file_get_contents($scenarioPath), true) : null;
$scenario = is_array($scenario) ? $scenario : [];
$answer = $scenario['answer'] ?? 'text';

$sleep = (float) ($scenario['sleep'] ?? 0);
if ($sleep > 0) {
    usleep((int) round($sleep * 1000000));
}

$reportedModel = $scenario['model'] ?? ($body['model'] ?? 'stand-in-model');

$respond = static function (int $status, array|string $payload, string $type = 'application/json'): void {
    http_response_code($status);
    header('Content-Type: '.$type);
    echo is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
};

// An answer whose only content is the given text, in the dialect of the path.
$textAnswer = static function (?string $text, ?array $usage) use ($anthropic, $reportedModel): array {
    if ($anthropic) {
        $answer = [
            'id' => 'msg_standin',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $reportedModel,
            'content' => [['type' => 'text', 'text' => (string) $text]],
            'stop_reason' => 'end_turn',
        ];
    } else {
        $answer = [
            'id' => 'chatcmpl-standin',
            'object' => 'chat.completion',
            'model' => $reportedModel,
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $text],
                'finish_reason' => 'stop',
            ]],
        ];
    }
    if ($usage !== null) {
        $answer['usage'] = $usage;
    }

    return $answer;
};

switch ($answer) {
    case 'text':
        $in = (int) ($scenario['input_tokens'] ?? 120);
        $out = (int) ($scenario['output_tokens'] ?? 30);
        $usage = match ($scenario['usage'] ?? 'full') {
            'full' => $anthropic
                ? ['input_tokens' => $in, 'output_tokens' => $out]
                : ['prompt_tokens' => $in, 'completion_tokens' => $out, 'total_tokens' => $in + $out],
            'input' => $anthropic ? ['input_tokens' => $in] : ['prompt_tokens' => $in],
            'output' => $anthropic ? ['output_tokens' => $out] : ['completion_tokens' => $out],
            default => null,
        };
        $respond(200, $textAnswer((string) ($scenario['text'] ?? 'OK'), $usage));
        break;

    case 'empty_content':
        $respond(200, $textAnswer('', null));
        break;

    case 'whitespace_content':
        $respond(200, $textAnswer(" \n\t  \n", null));
        break;

    case 'no_choices':
        $payload = $textAnswer('unused', null);
        unset($payload['choices'], $payload['content']);
        $respond(200, $payload);
        break;

    case 'tool_calls_only':
        if ($anthropic) {
            $respond(200, [
                'id' => 'msg_standin',
                'type' => 'message',
                'role' => 'assistant',
                'model' => $reportedModel,
                'content' => [['type' => 'tool_use', 'id' => 'toolu_standin', 'name' => 'lookup', 'input' => ['q' => 'x']]],
                'stop_reason' => 'tool_use',
            ]);
        } else {
            $respond(200, [
                'id' => 'chatcmpl-standin',
                'object' => 'chat.completion',
                'model' => $reportedModel,
                'choices' => [[
                    'index' => 0,
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_standin',
                            'type' => 'function',
                            'function' => ['name' => 'lookup', 'arguments' => '{"q":"x"}'],
                        ]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
            ]);
        }
        break;

    case 'not_json':
        $respond(200, '<html><body>this is not json</body></html>', 'text/html');
        break;

    case 'status':
        // The body echoes what the server received, so a test can prove none
        // of it travels any further than the HTTP client.
        $key = $headers['x-api-key'] ?? ($headers['authorization'] ?? '');
        $message = 'rejected key '.$key.' at host '.($headers['host'] ?? '');
        $pad = (int) ($scenario['pad'] ?? 0);
        if ($pad > 0) {
            $message .= ' '.str_repeat('x', $pad);
        }
        $respond((int) ($scenario['status'] ?? 500), ['error' => ['type' => 'standin_error', 'message' => $message]]);
        break;

    case 'redirect':
        http_response_code((int) ($scenario['status'] ?? 302));
        header('Location: '.(string) ($scenario['location'] ?? '/'));
        break;

    default:
        $respond(500, ['error' => ['message' => 'unknown stand-in scenario']]);
}

return true;
