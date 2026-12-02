<?php

namespace Tests\RealProcess\Support;

use ClarionApp\TelegramIntegration\Models\TelegramBotConfig;
use ClarionApp\TelegramIntegration\Models\TelegramUserLink;
use Illuminate\Support\Facades\DB;

/**
 * Helpers for situations that run on a linked Telegram chat: the bot and chat
 * link rows, a webhook update, and reading what the Bot API stand-in saw.
 * Only what channel delivery sends reaches the stand-in; the inbound chat job
 * builds its own client, so a situation never expects that job's own message.
 */
trait LinksTelegramChat
{
    protected const CHAT_ID = 424242;
    protected const WEBHOOK_SECRET = 'live-webhook-secret';

    protected function linkChat(int $userIndex = 0): void
    {
        $userId = $this->users[$userIndex]['id'];
        TelegramBotConfig::create([
            'user_id' => $userId,
            'bot_token' => $this->canaries()['bot'],
            'bot_username' => 'live_stand_in_bot',
            'bot_name' => 'Live Stand-in Bot',
            'is_active' => true,
            'webhook_url' => $this->live->webUrl() . '/webhook',
            'webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        TelegramUserLink::create([
            'user_id' => $userId,
            'telegram_chat_id' => self::CHAT_ID,
            'telegram_username' => 'live_user',
            'telegram_first_name' => 'Live',
            'is_active' => true,
            'linked_at' => now(),
        ]);
    }

    /** One chat message from the linked chat, through the live web front's webhook route. */
    protected function sayInChat(string $text): void
    {
        $response = $this->telegram->webhookUpdate(['message' => [
            'message_id' => random_int(1, 100000),
            'date' => time(),
            'chat' => ['id' => self::CHAT_ID, 'type' => 'private'],
            'from' => ['id' => self::CHAT_ID, 'is_bot' => false, 'first_name' => 'Live'],
            'text' => $text,
        ]], self::WEBHOOK_SECRET);
        $this->assertSame(200, $response->getStatusCode(), 'the live web front accepted the webhook update');
    }

    /** The conversation the chat message opened on the telegram channel. */
    protected function chatConversation(float $seconds = 60): object
    {
        $found = null;
        $this->live->waitUntil(function () use (&$found) {
            $found = DB::table('conversations')->where('user_id', $this->users[0]['id'])->where('channel', 'telegram')->first();

            return $found !== null;
        }, $seconds, 'the chat message opened a telegram conversation');

        return $found;
    }

    /**
     * Every sendMessage to the chat, in order, with the id the stand-in gave it
     * (its counter runs over sendMessage calls only).
     *
     * @return list<array{id: int, text: string, keyboard: bool}>
     */
    protected function sentToChat(): array
    {
        $sent = [];
        $id = 0;
        foreach ($this->telegram->calls('sendMessage') as $call) {
            $id++;
            if ((int) ($call['params']['chat_id'] ?? 0) === self::CHAT_ID) {
                $sent[] = [
                    'id' => $id,
                    'text' => (string) ($call['params']['text'] ?? ''),
                    'keyboard' => !empty($call['params']['reply_markup']['inline_keyboard']),
                ];
            }
        }

        return $sent;
    }

    /** @return list<array{message_id: int, text: string, keyboard: bool}> */
    protected function editsToChat(): array
    {
        $edits = [];
        foreach ($this->telegram->calls('editMessageText') as $call) {
            if ((int) ($call['params']['chat_id'] ?? 0) === self::CHAT_ID) {
                $edits[] = [
                    'message_id' => (int) ($call['params']['message_id'] ?? 0),
                    'text' => (string) ($call['params']['text'] ?? ''),
                    'keyboard' => !empty($call['params']['reply_markup']['inline_keyboard']),
                ];
            }
        }

        return $edits;
    }

    /** @return list<array{id: int, text: string, keyboard: bool}> the sent messages whose text contains $needle */
    protected function sentContaining(string $needle): array
    {
        return array_values(array_filter($this->sentToChat(), fn ($m) => str_contains($m['text'], $needle)));
    }
}
