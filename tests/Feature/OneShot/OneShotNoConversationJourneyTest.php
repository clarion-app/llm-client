<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * A successful one-shot request leaves no trace in the user's conversations:
 * no conversation or message is written, and the conversation list the user
 * sees is exactly what it was before the request.
 */
class OneShotNoConversationJourneyTest extends TestCase
{
    use OneShotJourney;

    private const LIST_URL = '/api/clarion-app/llm-client/conversation';

    private function seedExistingConversation(): Conversation
    {
        $conversation = Conversation::create([
            'server_id' => (string) $this->decoyServer->id,
            'model' => self::DECOY_MODEL,
            'title' => 'An earlier chat',
            'user_id' => (string) $this->journeyUser->id,
        ]);

        Message::create([
            'conversation_id' => $conversation->id,
            'role' => 'user',
            'user' => $this->journeyUser->name,
            'content' => 'Hello from before.',
        ]);
        Message::create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'user' => 'assistant',
            'content' => 'Hello back.',
        ]);

        return $conversation;
    }

    /** @return list<array{id: string, title: mixed}> */
    private function listedConversations(): array
    {
        $response = $this->actingAs($this->journeyUser, 'api')->getJson(self::LIST_URL);
        $response->assertOk();

        return array_map(
            fn (array $row) => ['id' => (string) $row['id'], 'title' => $row['title'] ?? null],
            $response->json(),
        );
    }

    #[Test]
    public function a_successful_ask_writes_no_conversation_or_message_and_leaves_the_list_unchanged(): void
    {
        $existing = $this->seedExistingConversation();
        $this->namedStandIn->scenario(['answer' => 'text', 'text' => 'Clarion is a personal assistant written in PHP.']);

        $userId = (string) $this->journeyUser->id;
        $conversationsBefore = Conversation::where('user_id', $userId)->count();
        $messagesBefore = Message::whereIn(
            'conversation_id',
            Conversation::where('user_id', $userId)->pluck('id'),
        )->count();
        $allConversationsBefore = Conversation::count();
        $allMessagesBefore = Message::count();
        $listBefore = $this->listedConversations();

        $this->assertSame(1, $conversationsBefore);
        $this->assertSame(2, $messagesBefore);
        $this->assertSame([['id' => (string) $existing->id, 'title' => 'An earlier chat']], $listBefore);

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the one-shot request must succeed for this check to mean anything; failure: '
                .($result->failureKind?->name ?? 'none').' / '.($result->reason ?? ''),
        );
        $this->assertSame('Clarion is a personal assistant written in PHP.', $result->text);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received exactly one request');

        $this->assertSame($conversationsBefore, Conversation::where('user_id', $userId)->count());
        $this->assertSame(
            $messagesBefore,
            Message::whereIn('conversation_id', Conversation::where('user_id', $userId)->pluck('id'))->count(),
        );
        $this->assertSame($allConversationsBefore, Conversation::count(), 'no conversation was written for anyone');
        $this->assertSame($allMessagesBefore, Message::count(), 'no message was written anywhere');

        $this->assertSame($listBefore, $this->listedConversations());
    }
}
