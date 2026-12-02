<?php

namespace Tests\Fixtures\Progress;

use ClarionApp\LlmClient\Contracts\ConversationChannelDelivery;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\ValueObjects\DeliveryResult;
use Illuminate\Support\Carbon;

/**
 * A channel adapter that can only deliver plain text: it cannot edit a
 * message or attach a control. It records each delivery with the clock at
 * that moment.
 *
 * It implements ConversationChannelDelivery and nothing else.
 */
class RecordingDeliverOnlyDelivery implements ConversationChannelDelivery
{
    /** @var list<array{conversation_id: string, text: string, at: Carbon}> */
    public array $deliveries = [];

    public function __construct(private string $channelName = 'telegram')
    {
    }

    public function channel(): string
    {
        return $this->channelName;
    }

    public function deliver(Conversation $conversation, string $text): DeliveryResult
    {
        $this->deliveries[] = ['conversation_id' => (string) $conversation->id, 'text' => $text, 'at' => Carbon::now()];

        return DeliveryResult::ok();
    }
}
