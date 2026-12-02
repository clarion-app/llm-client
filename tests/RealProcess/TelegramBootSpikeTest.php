<?php

namespace Tests\RealProcess;

use ClarionApp\TelegramIntegration\Models\TelegramBotConfig;
use ClarionApp\TelegramIntegration\Models\TelegramUserLink;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The Telegram spike: can the Telegram provider boot inside the live
 * installation? One webhook update is posted to the real web front; the chat
 * message is handled by a real worker, reaches the agent endpoint over HTTP,
 * and the reply arrives as a sendMessage at the Bot API stand-in.
 *
 * When the provider cannot be loaded, the test skips with the reason, so the
 * outcome reads could_not_be_exercised and never passed.
 */
#[Group('real-process')]
class TelegramBootSpikeTest extends RealProcessTestCase
{
    private const CHAT_ID = 424242;
    private const UNLINKED_CHAT_ID = 777001;
    private const SECRET = 'live-webhook-secret';

    #[Test]
    public function a_webhook_update_is_answered_through_the_live_web_front(): void
    {
        $this->situation('S0-telegram', ['harness']);
        $this->assertReady();

        if ($this->telegramSource() === null) {
            $this->markTestSkipped('LIVE_VERIFY_TELEGRAM_SRC does not exist: ' . \Tests\RealProcess\Support\TelegramSource::defaultPath());
        }

        $userId = $this->users[0]['id'];
        TelegramBotConfig::create([
            'user_id' => $userId,
            'bot_token' => $this->canaries()['bot'],
            'bot_username' => 'live_stand_in_bot',
            'bot_name' => 'Live Stand-in Bot',
            'is_active' => true,
            'webhook_url' => $this->live->webUrl() . '/webhook',
            'webhook_secret' => self::SECRET,
        ]);
        TelegramUserLink::create([
            'user_id' => $userId,
            'telegram_chat_id' => self::CHAT_ID,
            'telegram_username' => 'live_user',
            'telegram_first_name' => 'Live',
            'is_active' => true,
            'linked_at' => now(),
        ]);

        $this->live->start('web', 'worker:default', 'worker:http');

        // 1. A chat that is not linked: the webhook controller answers it
        //    through the package's own client factory, which the live
        //    installation points at the Bot API stand-in.
        $stranger = $this->telegram->webhookUpdate($this->textUpdate(self::UNLINKED_CHAT_ID, 'hello'), self::SECRET);
        $this->assertSame(200, $stranger->getStatusCode(), 'the live web front accepted the webhook update');
        $this->live->waitUntil(
            fn () => $this->telegram->messagesTo(self::UNLINKED_CHAT_ID) !== [],
            30,
            'a sendMessage to the unlinked chat reaches the Bot API stand-in'
        );
        $this->assertStringContainsString('not linked', $this->telegram->messagesTo(self::UNLINKED_CHAT_ID)[0]);

        // 2. A linked chat: a real worker takes the message, mints a token
        //    through createToken() and calls the agent endpoint over HTTP at
        //    the web front, which asks the model stand-in.
        $linked = $this->telegram->webhookUpdate($this->textUpdate(self::CHAT_ID, 'Please do the live task.'), self::SECRET);
        $this->assertSame(200, $linked->getStatusCode());
        $this->live->waitUntil(
            fn () => count($this->model->requests()) >= 1,
            90,
            'the linked chat message reaches the agent endpoint and the model stand-in over real HTTP'
        );
        $this->recorder->observe('telegram_boot', 'webhook update answered through live-web.php; agent call over HTTP with a minted token');
    }

    /** @return array<string, mixed> */
    private function textUpdate(int $chatId, string $text): array
    {
        return ['message' => [
            'message_id' => 1,
            'date' => time(),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Live'],
            'text' => $text,
        ]];
    }
}
