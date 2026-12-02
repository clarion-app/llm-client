<?php

namespace Tests\RealProcess;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LinksTelegramChat;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S8 and S9: the server half of the Telegram checks, through the package's
 * real channel delivery against the Bot API stand-in.
 *
 * What the inbound chat job sends on its own is not asserted: that job builds
 * its own client and does not reach the stand-in. Both situations assert what
 * llm-client delivers through the conversation's channel.
 */
#[Group('real-process')]
class TelegramLiveTest extends RealProcessTestCase
{
    use LinksTelegramChat;
    use ReadsLiveState;

    private const CLOSING = 'Telegram live reply: all steps are done.';

    private function skipWithoutTelegram(): void
    {
        if ($this->telegramSource() === null) {
            $this->markTestSkipped('LIVE_VERIFY_TELEGRAM_SRC does not exist: ' . \Tests\RealProcess\Support\TelegramSource::defaultPath());
        }
    }

    #[Test]
    public function web_restart_mid_task_delivers_the_reply_in_the_chat(): void
    {
        $this->situation('S8', ['C134-2']);
        $this->assertReady();
        $this->skipWithoutTelegram();

        $this->model->setScenario(
            LiveScenario::new()
                ->rule(['assistant_tool_turns' => 0], ['tool_calls' => [LiveScenario::ledgerWrite('c1', 1), LiveScenario::listApplications('a0')], 'chunk_delay_ms' => 100])
                ->rule(['assistant_tool_turns' => 1], ['tool_calls' => [LiveScenario::ledgerWrite('c2', 2), LiveScenario::listApplications('a1')], 'chunk_delay_ms' => 100])
                ->rule(['assistant_tool_turns' => 2], ['content' => self::CLOSING])
                ->helperAnswersAtOnce()
                ->otherwise(self::CLOSING)
        );
        $this->linkChat();
        $this->live->start('web', 'worker:default', 'worker:default#2', 'worker:http', 'cron');

        $this->sayInChat('Please do the live task.');
        $conversation = $this->chatConversation();
        $run = $this->waitForRun($conversation->id);

        // The agent request runs inside the web front: kill it while the second write is in flight.
        $this->live->waitForLedger('started', 'c2', 60);
        $killedAt = microtime(true);
        $this->live->kill('web');
        usleep(2_000_000);
        $this->live->start('web');

        $this->live->waitUntil(
            fn () => DB::table('agent_runs')->where('id', $run->id)->value('end_state') === 'completed',
            120,
            'the run resumed and completed after the web front was restarted'
        );
        $this->live->waitUntil(fn () => $this->sentContaining(self::CLOSING) !== [], 60, 'the reply arrives as a sendMessage to the chat');

        // Once: give a duplicate time to show itself.
        usleep(8_000_000);
        $this->assertCount(1, $this->sentContaining(self::CLOSING), 'the reply reached the chat once');

        $resumed = DB::table('agent_run_resume_events')->where('run_id', $run->id)->where('kind', 'resume_started')->count();
        $this->assertSame(1, $resumed, 'the run shows one resume');
        $row = DB::table('agent_runs')->where('id', $run->id)->first();
        $this->assertSame(1, (int) $row->resume_count);
        $this->assertSame(1, DB::table('agent_runs')->where('conversation_id', $conversation->id)->where('kind', 'interactive')->count(), 'no second interactive run (the title run is system-initiated)');

        $calls = $this->ledgerByCall();
        $this->assertSame(1, $calls['c1']['done'] ?? 0, 'the first write was not repeated');
        $this->assertLessThanOrEqual(2, $calls['c2']['started'] ?? 0, 'the interrupted write is started at most once more');

        $delivered = $this->sentContaining(self::CLOSING)[0];
        $this->recorder->observe('reply_in_chat_after_kill_s', round($this->telegram->calls('sendMessage')[$delivered['id'] - 1]['at'] - $killedAt, 1));
        $this->recorder->observe('resume_count', (int) $row->resume_count);
        $this->recorder->observe('chat_job_own_sends', 'not asserted: the inbound chat job builds its own client and does not reach the stand-in');
    }

    #[Test]
    public function question_answered_on_the_web_replies_in_the_chat(): void
    {
        $this->situation('S9', ['C131-4']);
        $this->assertReady();
        $this->skipWithoutTelegram();

        $ask = ['id' => 'q1', 'name' => 'ask_user', 'arguments' => [
            'question' => 'Which colour should the live task use?',
            'choices' => ['Red', 'Green', 'Blue'],
        ]];
        $this->model->setScenario(
            LiveScenario::new()
                ->rule(['assistant_tool_turns' => 0], ['tool_calls' => [$ask], 'chunk_delay_ms' => 50])
                ->rule(['assistant_tool_turns' => 1], ['content' => self::CLOSING])
                ->helperAnswersAtOnce()
                ->otherwise(self::CLOSING)
        );
        $this->linkChat();
        $this->live->start('web', 'worker:default', 'worker:default#2', 'worker:http', 'cron');

        $this->sayInChat('Pick a colour and finish.');
        $conversation = $this->chatConversation();

        $question = null;
        $this->live->waitUntil(function () use ($conversation, &$question) {
            $question = DB::table('agent_questions')->where('conversation_id', $conversation->id)->where('state', 'pending')->first();

            return $question !== null;
        }, 90, 'a pending question on the telegram conversation');

        $this->live->waitUntil(fn () => array_filter($this->sentToChat(), fn ($m) => $m['keyboard']) !== [], 30, 'the question reaches the chat with its keyboard');
        $prompts = array_values(array_filter($this->sentToChat(), fn ($m) => $m['keyboard']));
        $this->assertCount(1, $prompts, 'one prompt with a keyboard');
        $this->assertStringContainsString('Which colour should the live task use?', $prompts[0]['text']);
        $this->assertSame([], $this->editsToChat(), 'nothing edited while the question waits');
        $this->assertSame([], $this->sentContaining(self::CLOSING));

        // The answer comes from the web, through the real route.
        $answer = $this->clientFor(0)->answer($question->id, [2]);
        $this->assertSame(201, $answer->getStatusCode(), 'the answer was accepted: ' . substr((string) $answer->getBody(), 0, 300));

        $this->live->waitUntil(fn () => $this->sentContaining(self::CLOSING) !== [], 90, 'the reply arrives as a sendMessage to the chat');
        $this->live->waitUntil(fn () => $this->editsToChat() !== [], 30, "the prompt's keyboard is edited");

        $edits = $this->editsToChat();
        $this->assertCount(1, $edits, 'the prompt was edited once');
        $this->assertSame($prompts[0]['id'], $edits[0]['message_id'], 'the edit is of the prompt message');
        $this->assertFalse($edits[0]['keyboard'], 'the edited prompt no longer offers the options');
        $this->assertStringEndsWith('Answered: 2. Green', trim($edits[0]['text']), 'the edited prompt ends with the answered state');
        $this->assertCount(1, $this->sentContaining(self::CLOSING), 'the reply reached the chat once');
        $this->assertSame('answered', DB::table('agent_questions')->where('id', $question->id)->value('state'));
        $this->recorder->observe('edited_prompt_text', substr($edits[0]['text'], 0, 200));
    }
}
