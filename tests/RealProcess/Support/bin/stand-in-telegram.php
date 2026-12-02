<?php

/**
 * A local Telegram Bot API, run under `php -S` as its router.
 *
 * Answers /bot<token>/<method> with Telegram-shaped results. Every call is
 * logged with the token in the path replaced by `<token>`. State (the
 * message-id counter, the queued updates, one-shot failures) lives in files,
 * because each request runs in its own PHP process.
 */

$dir = getenv('STAND_IN_TELEGRAM_DIR') ?: sys_get_temp_dir();
$callsPath = $dir . '/calls.jsonl';
$updatesPath = $dir . '/updates.json';
$counterPath = $dir . '/counter';
$failPath = $dir . '/fail.json';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$reply = static function (int $status, array $body): bool {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);

    return true;
};

if (!preg_match('#^/bot([^/]+)/([A-Za-z]+)$#', $path, $m)) {
    return $reply(404, ['ok' => false, 'error_code' => 404, 'description' => 'Not Found']);
}

[, $token, $method] = $m;
$raw = (string) file_get_contents('php://input');
$params = json_decode($raw, true);
if (!is_array($params)) {
    $params = $_POST ?: [];
}
if ($_GET) {
    $params += $_GET;
}

$locked = static function (string $file, callable $fn) {
    $handle = fopen($file, 'c+');
    flock($handle, LOCK_EX);
    $contents = stream_get_contents($handle);
    $result = $fn($contents);
    if (is_array($result) && array_key_exists('write', $result)) {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, $result['write']);
        $result = $result['return'];
    }
    flock($handle, LOCK_UN);
    fclose($handle);

    return $result;
};

file_put_contents($callsPath, json_encode([
    'at' => microtime(true),
    'method' => $method,
    'params' => $params,
    'token' => '<token>',
]) . "\n", FILE_APPEND | LOCK_EX);

// One-shot failure injection.
$failure = $locked($failPath, static function (string $contents) use ($method) {
    $queued = json_decode($contents, true) ?: [];
    foreach ($queued as $i => $entry) {
        if ($entry['method'] === $method) {
            array_splice($queued, $i, 1);

            return ['write' => json_encode($queued), 'return' => $entry];
        }
    }

    return ['write' => json_encode($queued), 'return' => null];
});
if ($failure !== null) {
    return $reply((int) $failure['code'], ['ok' => false, 'error_code' => (int) $failure['code'], 'description' => (string) $failure['description']]);
}

$nextId = static function () use ($locked, $counterPath): int {
    return $locked($counterPath, static function (string $contents) {
        $next = ((int) trim($contents)) + 1;

        return ['write' => (string) $next, 'return' => $next];
    });
};

$message = static function (int $id) use ($params): array {
    return [
        'message_id' => $id,
        'date' => time(),
        'chat' => ['id' => (int) ($params['chat_id'] ?? 0), 'type' => 'private'],
        'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Live Stand-in Bot', 'username' => 'live_stand_in_bot'],
        'text' => (string) ($params['text'] ?? ''),
    ];
};

switch ($method) {
    case 'getMe':
        return $reply(200, ['ok' => true, 'result' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Live Stand-in Bot', 'username' => 'live_stand_in_bot']]);

    case 'sendMessage':
        return $reply(200, ['ok' => true, 'result' => $message($nextId())]);

    case 'editMessageText':
    case 'editMessageReplyMarkup':
        return $reply(200, ['ok' => true, 'result' => $message((int) ($params['message_id'] ?? $nextId()))]);

    case 'answerCallbackQuery':
    case 'deleteMessage':
    case 'setWebhook':
    case 'deleteWebhook':
        return $reply(200, ['ok' => true, 'result' => true]);

    case 'getUpdates':
        $offset = (int) ($params['offset'] ?? 0);
        $wait = min((int) ($params['timeout'] ?? 0), 2);
        $deadline = microtime(true) + $wait;
        do {
            $updates = $locked($updatesPath, static function (string $contents) use ($offset) {
                $all = json_decode($contents, true) ?: [];

                return array_values(array_filter($all, static fn ($u) => ($u['update_id'] ?? 0) >= $offset));
            });
            if ($updates !== [] || microtime(true) >= $deadline) {
                break;
            }
            usleep(200_000);
        } while (true);

        return $reply(200, ['ok' => true, 'result' => $updates]);
}

return $reply(404, ['ok' => false, 'error_code' => 404, 'description' => 'Not Found: method not implemented by the stand-in']);
