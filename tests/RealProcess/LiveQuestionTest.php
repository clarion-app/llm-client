<?php

namespace Tests\RealProcess;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealProcess\Support\LiveClient;
use Tests\RealProcess\Support\LiveScenario;
use Tests\RealProcess\Support\ReadsLiveState;

/**
 * S3 and S4: a question the agent asked survives every process of the
 * installation being killed and started again, and the answer typed
 * afterwards over real HTTP is carried out once.
 */
#[Group('real-process')]
class LiveQuestionTest extends RealProcessTestCase
{
    use ReadsLiveState;

    private const CLOSING = 'Thanks, the live task is complete.';

    /** @param array<string, mixed> $extra more ask_user arguments */
    private function askingScenario(array $extra = []): LiveScenario
    {
        $ask = ['id' => 'q1', 'name' => 'ask_user', 'arguments' => [
            'question' => 'Which colour should the live task use?',
            'choices' => ['Red', 'Green', 'Blue'],
        ] + $extra];

        return LiveScenario::new()
            ->rule(['assistant_tool_turns' => 0], ['tool_calls' => [$ask], 'chunk_delay_ms' => 50])
            ->rule(['assistant_tool_turns' => 1], ['content' => self::CLOSING])
            ->helperAnswersAtOnce()
            ->otherwise('The live task is complete.');
    }

    private function waitForQuestion(string $conversationId, string $state, float $seconds): object
    {
        $found = null;
        $this->live->waitUntil(function () use ($conversationId, $state, &$found) {
            $found = DB::table('agent_questions')->where('conversation_id', $conversationId)->where('state', $state)->first();

            return $found !== null;
        }, $seconds, "a {$state} question for the conversation");

        return $found;
    }

    /** Requests to the model that carry the answer back: the turns after the question. @return list<array<string, mixed>> */
    private function continuationRequests(): array
    {
        return array_values(array_filter($this->model->requests(), fn ($r) => ($r['assistant_tool_turns'] ?? 0) >= 1 && ($r['path'] ?? '') === '/v1/chat/completions'));
    }

    private function assertContinuedOnce(object $run, string $conversationId, string $expectInModelRequest): void
    {
        $this->live->waitUntil(
            fn () => DB::table('agent_runs')->where('id', $run->id)->value('end_state') === 'completed',
            90,
            'the task completes after the answer'
        );

        $this->assertSame(1, DB::table('agent_runs')->where('conversation_id', $conversationId)->count(), 'the continuation is in the same run, no second run');

        $continuations = $this->continuationRequests();
        $this->assertCount(1, $continuations, 'the model was asked to continue exactly once');
        $this->assertStringContainsString($expectInModelRequest, (string) $continuations[0]['last_tool_result'], "the model's next request contains the answer");

        $closing = array_filter($this->agentReplies($conversationId), fn ($m) => $m->content === self::CLOSING);
        $this->assertCount(1, $closing, 'one reply was delivered');
    }

    #[Test]
    public function question_survives_full_restart(): void
    {
        $this->situation('S3', ['C130-3']);
        $this->assertReady();
        $this->model->setScenario($this->askingScenario());

        $this->live->start('web', 'worker:http', 'worker:default', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);

        $this->assertSame(201, $client->startTask($conversation->id, 'Pick a colour and finish.')->getStatusCode());
        $run = $this->waitForRun($conversation->id);
        $question = $this->waitForQuestion($conversation->id, 'pending', 60);
        $this->assertSame(['Red', 'Green', 'Blue'], json_decode((string) $question->choices, true));
        $this->assertSame(0, count($this->continuationRequests()), 'nothing continues while the question waits');

        $this->live->restartAll();

        // The restarted installation answers the question; two sweeps must not take the waiting run over.
        $this->live->waitForCommandStart('llm-client:resume-interrupted-runs', 60);
        $this->assertSame('in_progress', DB::table('agent_runs')->where('id', $run->id)->value('end_state'));

        $answer = $client->answer($question->id, [2]);
        $this->assertSame(201, $answer->getStatusCode(), 'the answer was accepted: ' . substr((string) $answer->getBody(), 0, 300));

        $this->assertContinuedOnce($run, $conversation->id, 'Green');
        $row = DB::table('agent_questions')->where('id', $question->id)->first();
        $this->assertSame('answered', $row->state);
        $this->assertSame([['number' => 2, 'text' => 'Green']], json_decode((string) $row->answer_selected, true));
        $this->assertNotNull($row->resumed_at, 'the question is marked resumed');
        $this->recorder->observe('model_next_request_tool_result', substr((string) $this->continuationRequests()[0]['last_tool_result'], 0, 200));
    }

    #[Test]
    public function stopped_question_survives_full_restart(): void
    {
        $this->situation('S4', ['C132-4']);
        $this->assertReady();
        $this->model->setScenario($this->askingScenario(['if_unanswered' => 'stop', 'wait_minutes' => 1]));

        $this->live->start('web', 'worker:http', 'worker:default', 'cron');
        $client = $this->clientFor(0);
        $conversation = $this->makeConversation(0);

        $this->assertSame(201, $client->startTask($conversation->id, 'Pick a colour and finish.')->getStatusCode());
        $run = $this->waitForRun($conversation->id);
        $question = $this->waitForQuestion($conversation->id, 'pending', 60);

        // One minute window, then the expiry sweep under the scheduler stops the question.
        $askedAt = microtime(true);
        $stopped = $this->waitForQuestion($conversation->id, 'stopped', 180);
        $this->assertSame($question->id, $stopped->id);
        $this->assertSame(0, count($this->continuationRequests()), 'a stopped question does not continue the task');
        $this->recorder->observe('stopped_seen_after_s_from_pending', round(microtime(true) - $askedAt, 1));

        $this->live->restartAll();
        $this->live->waitForCommandStart('llm-client:resume-interrupted-runs', 60);
        $this->assertSame('in_progress', DB::table('agent_runs')->where('id', $run->id)->value('end_state'), 'the stopped task is still waiting for its answer');

        $answer = $client->answer($question->id, [2]);
        $this->assertSame(201, $answer->getStatusCode(), 'the late answer was accepted: ' . substr((string) $answer->getBody(), 0, 300));

        $this->assertContinuedOnce($run, $conversation->id, 'Green');
        $this->assertSame('answered', DB::table('agent_questions')->where('id', $question->id)->value('state'));
        $progress = LiveClient::json($client->progress($run->id));
        $this->assertSame('finished', $progress['state'] ?? null);
    }
}
