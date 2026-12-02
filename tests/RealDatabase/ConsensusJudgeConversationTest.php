<?php

namespace Tests\RealDatabase;

use ClarionApp\LlmClient\Models\ConsensusRequest;
use ClarionApp\LlmClient\Services\ConsensusService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Before the judge is asked, the request opens a conversation for the judge's
 * call. The `conversations.model` column has no default, so the engine the
 * package runs on in production refuses a row that leaves it out. SQLite, which
 * the fast suite uses, accepts it, so every multi-opinion request that reached
 * its judge ended "failed" on a real installation.
 */
#[Group('real-db')]
class ConsensusJudgeConversationTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['consensus_requests', 'agent_delegations', 'messages', 'conversations', 'role_assignments'];

    #[Test]
    public function a_request_that_reaches_its_judge_opens_the_judge_conversation_on_the_real_engine(): void
    {
        $this->assertReady();

        $conversationId = (string) Str::uuid();
        $userId = (string) Str::uuid();
        $requestId = (string) Str::uuid();
        $batchId = (string) Str::uuid();
        $now = now();

        DB::table('conversations')->insert([
            'id' => $conversationId, 'user_id' => $userId, 'model' => 'live-model', 'character' => 'assistant',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $service = app(ConsensusService::class);
        DB::table('consensus_requests')->insert([
            'id' => $requestId,
            'conversation_id' => $conversationId,
            'owner_user_id' => $userId,
            'question' => 'Which colour is best?',
            'batch_id' => $batchId,
            'dispatched_count' => 2,
            'quorum_required' => 2,
            'status' => 'in_progress',
            'started_at' => $now->format('Y-m-d H:i:s.u'),
            'finish_holder' => $service->finishLease()->nonce(),
            'finish_lease_expires_at' => $now->copy()->addMinutes(5)->format('Y-m-d H:i:s.u'),
            'finish_attempts' => 0,
        ]);

        $results = [];
        foreach (['d1', 'd2'] as $callId) {
            $delegationId = (string) Str::uuid();
            DB::table('agent_delegations')->insert([
                'id' => $delegationId,
                'parent_conversation_id' => $conversationId,
                'helper_agent_id' => (string) Str::uuid(),
                'helper_conversation_id' => (string) Str::uuid(),
                'owner_user_id' => $userId,
                'task' => 'Which colour is best?',
                'depth' => 1,
                'status' => 'completed',
                'batch_id' => $batchId,
                'origin' => 'delegate_to_helper',
                'result_status' => 'success',
                'result_summary' => "Answer {$callId}.",
                'started_at' => $now->format('Y-m-d H:i:s.u'),
                'completed_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $results[$callId] = ['status' => 'success', 'delegation_id' => $delegationId];
        }

        $service->finalize(ConsensusRequest::findOrFail($requestId), $results);

        $request = DB::table('consensus_requests')->where('id', $requestId)->first();
        $this->assertSame('failed', $request->status, 'no judge model is assigned, so the request is unreconciled');
        $this->assertStringNotContainsString('SQLSTATE', (string) $request->failure_reason, 'the failure is the missing judge, not the engine refusing a row: ' . $request->failure_reason);
        $this->assertStringContainsString('judge', (string) $request->failure_reason);
        $this->assertSame(1, DB::table('conversations')->where('channel', 'consensus-reconciliation')->count(), 'the judge conversation was opened');
    }
}
