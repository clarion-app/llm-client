<?php

/**
 * A local OpenAI-compatible model server, run under `php -S` as its router.
 *
 * What it answers is a pure function of the request's messages and the
 * scenario file, never of a counter in this process, so a resumed or
 * concurrent worker is served the answer the first one would have been.
 * One JSON line per request goes to the log. The Authorization header is
 * logged as `present`, never as its value.
 */

$scenarioPath = getenv('STAND_IN_SCENARIO') ?: '';
$logPath = getenv('STAND_IN_LOG') ?: '';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

$json = static function (int $status, array $body): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
};

$log = static function (array $entry) use ($logPath): void {
    if ($logPath === '') {
        return;
    }
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX);
};

$text = static function (mixed $content): string {
    if (is_string($content)) {
        return $content;
    }
    if (is_array($content)) {
        $parts = [];
        foreach ($content as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $parts[] = $part['text'];
            } elseif (is_string($part)) {
                $parts[] = $part;
            }
        }

        return implode("\n", $parts);
    }

    return '';
};

if ($method === 'GET' && $path === '/v1/models') {
    $json(200, ['object' => 'list', 'data' => [['id' => 'live-model', 'object' => 'model', 'owned_by' => 'stand-in']]]);

    return true;
}

if ($method === 'POST' && $path === '/v1/embeddings') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $inputs = $body['input'] ?? [];
    $inputs = is_array($inputs) ? $inputs : [$inputs];
    $data = [];
    foreach (array_values($inputs) as $i => $input) {
        $hash = hash('sha256', (string) (is_string($input) ? $input : json_encode($input)), true);
        $vector = [];
        for ($d = 0; $d < 8; $d++) {
            $vector[] = (ord($hash[$d]) - 128) / 128;
        }
        $data[] = ['object' => 'embedding', 'index' => $i, 'embedding' => $vector];
    }
    $log(['at' => microtime(true), 'path' => $path, 'status' => 200, 'matched_rule' => 'embeddings']);
    $json(200, ['object' => 'list', 'data' => $data, 'model' => 'live-model', 'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1]]);

    return true;
}

if ($method !== 'POST' || $path !== '/v1/chat/completions') {
    $json(404, ['error' => ['message' => 'not found']]);

    return true;
}

$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$messages = is_array($body['messages'] ?? null) ? $body['messages'] : [];
$stream = (bool) ($body['stream'] ?? false);

$assistantToolTurns = 0;
$userText = '';
$systemText = '';
$lastToolResult = '';
$allText = '';
foreach ($messages as $message) {
    $role = $message['role'] ?? '';
    $content = $text($message['content'] ?? null);
    $allText .= $content . "\n";
    if ($role === 'assistant' && !empty($message['tool_calls'])) {
        $assistantToolTurns++;
    }
    if ($role === 'user') {
        $userText .= $content . "\n";
    }
    if ($role === 'system') {
        $systemText .= $content . "\n";
    }
    if ($role === 'tool') {
        $lastToolResult = $content;
    }
}

$facts = [
    'assistant_tool_turns' => $assistantToolTurns,
    'helper_task' => str_contains($userText, "## Task\n"),
    'judge' => str_contains($systemText, 'reconciling several independent contributors'),
];

$scenario = ($scenarioPath !== '' && is_file($scenarioPath)) ? (json_decode((string) file_get_contents($scenarioPath), true) ?: []) : [];

if (($scenario['unavailable_until'] ?? 0) > microtime(true)) {
    $log(['at' => microtime(true), 'path' => $path, 'stream' => $stream, 'matched_rule' => 'unavailable', 'status' => 503]);
    $json(503, ['error' => ['message' => 'service unavailable']]);

    return true;
}

$matched = null;
$matchedLabel = 'none';
foreach (($scenario['rules'] ?? []) as $index => $rule) {
    $when = $rule['when'] ?? [];
    $ok = true;
    foreach ($when as $key => $expected) {
        $ok = match ($key) {
            'assistant_tool_turns' => $facts['assistant_tool_turns'] === (int) $expected,
            'user_contains' => str_contains($userText, (string) $expected),
            'last_tool_result_contains' => str_contains($lastToolResult, (string) $expected),
            'helper_task' => $facts['helper_task'] === (bool) $expected,
            'judge' => $facts['judge'] === (bool) $expected,
            'default' => (bool) $expected,
            default => false,
        };
        if (!$ok) {
            break;
        }
    }
    if ($ok) {
        $matched = $rule['reply'] ?? [];
        $matchedLabel = $rule['label'] ?? ('rule#' . $index . ':' . implode('+', array_keys($when)));
        break;
    }
}

if ($matched === null) {
    $matched = ['content' => 'The live task is complete.'];
    $matchedLabel = 'builtin-default';
}

$log([
    'at' => microtime(true),
    'path' => $path,
    'model' => $body['model'] ?? null,
    'stream' => $stream,
    'authorization' => isset($_SERVER['HTTP_AUTHORIZATION']) ? 'present' : 'absent',
    'assistant_tool_turns' => $assistantToolTurns,
    'matched_rule' => $matchedLabel,
    'status' => 200,
    'last_tool_result' => substr($lastToolResult, 0, 4000),
    'body_text' => substr($allText, 0, 30000),
]);

if (($matched['delay_ms'] ?? 0) > 0) {
    usleep((int) $matched['delay_ms'] * 1000);
}

$usage = $matched['usage'] ?? ['prompt_tokens' => 10, 'completion_tokens' => 10];
$toolCalls = [];
foreach (($matched['tool_calls'] ?? []) as $i => $call) {
    $toolCalls[] = [
        'index' => $i,
        'id' => $call['id'] ?? ('call_' . $i),
        'type' => 'function',
        'function' => [
            'name' => $call['name'],
            'arguments' => is_string($call['arguments'] ?? null) ? $call['arguments'] : json_encode($call['arguments'] ?? new stdClass()),
        ],
    ];
}
$content = $matched['content'] ?? null;
$finish = $toolCalls !== [] ? 'tool_calls' : 'stop';
$id = 'chatcmpl-' . bin2hex(random_bytes(6));

if (!$stream) {
    $message = ['role' => 'assistant', 'content' => $toolCalls === [] ? (string) $content : null];
    if ($toolCalls !== []) {
        $message['tool_calls'] = array_map(static function ($call) {
            unset($call['index']);

            return $call;
        }, $toolCalls);
    }
    $json(200, [
        'id' => $id,
        'object' => 'chat.completion',
        'model' => $body['model'] ?? 'live-model',
        'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finish]],
        'usage' => $usage + ['total_tokens' => ($usage['prompt_tokens'] ?? 0) + ($usage['completion_tokens'] ?? 0)],
    ]);

    return true;
}

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');
while (ob_get_level() > 0) {
    ob_end_flush();
}

$chunkDelay = (int) ($matched['chunk_delay_ms'] ?? 0);
$send = static function (array $delta, ?string $finishReason = null, ?array $withUsage = null) use ($id, $body, $chunkDelay): void {
    $payload = [
        'id' => $id,
        'object' => 'chat.completion.chunk',
        'model' => $body['model'] ?? 'live-model',
        'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finishReason]],
    ];
    if ($withUsage !== null) {
        $payload['usage'] = $withUsage;
    }
    echo 'data: ' . json_encode($payload) . "\n\n";
    flush();
    if ($chunkDelay > 0) {
        usleep($chunkDelay * 1000);
    }
};

$send(['role' => 'assistant']);
if ($toolCalls !== []) {
    foreach ($toolCalls as $call) {
        $send(['tool_calls' => [$call]]);
    }
} else {
    $pieces = str_split((string) $content, 24) ?: [''];
    foreach ($pieces as $piece) {
        $send(['content' => $piece]);
    }
}
$send([], $finish, $usage);
echo "data: [DONE]\n\n";
flush();

return true;
