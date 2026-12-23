<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Jobs\EmitRunProgressJob;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\AgentRunResumeEvent;
use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Services\CallValidatorInterface;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\LlmClient\Services\McpToolRegistry;
use ClarionApp\LlmClient\Services\ResumeEventLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\LegacyIdsFixture;
use Tests\TestCase;

/**
 * Rows stored on Laravel 11, with the ids that line made, sit next to rows
 * made now and are read, listed and acted on exactly as an all-new set is:
 * the progress sweep pushes each run once, the resume-events listing keeps
 * its order, a stored confirmation token goes ahead once and a stored tool
 * session still works for its owner.
 *
 * Each test runs twice: once with the stored rows as Laravel 11 left them,
 * and once with the same rows under ids made now, so the two results can
 * only agree if neither depends on which line made the ids. The clock is
 * frozen at the instant the stored rows were captured, so the stored token
 * is still unexpired and the stored status message is still due.
 */
class MixedIdReadTest extends TestCase
{
    use RefreshDatabase;
    use LegacyIdsFixture;

    private const ENDPOINT = '/api/clarion-app/llm-client/mcp';

    private User $owner;

    /** @var array<string, string> kind => the id its stored row has in this run */
    private array $rowIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['llm-client.run_trace.enabled' => true, 'llm-client.progress.enabled' => true]);
        Carbon::setTestNow($this->legacyCaptureInstant());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function idSets(): array
    {
        return [
            'Laravel 11 ids among ids made now' => ['legacy'],
            'all ids made now' => ['new'],
        ];
    }

    /** Insert the stored rows, under their Laravel 11 ids or under ids made now. */
    private function storeRows(string $set): void
    {
        $map = [];
        foreach ($this->legacyIds()['kinds'] as $kind => $entry) {
            $id = $set === 'legacy' ? $entry['row_id'] : (string) (new $entry['class']())->newUniqueId();
            $map[$entry['row_id']] = $id;
            $this->rowIds[$kind] = $id;
        }
        $this->insertLegacyRows(null, $set === 'legacy' ? [] : $map);

        $this->owner = User::findOrFail($this->legacyIds()['user_id']);
        if ($set === 'legacy') {
            foreach ($this->legacyIds()['kinds'] as $kind => $entry) {
                $this->assertSame($entry['row_id'], $this->rowIds[$kind]);
            }
        }
    }

    #[Test]
    #[DataProvider('idSets')]
    public function the_progress_sweep_pushes_each_run_with_a_due_status_message_once(string $set): void
    {
        $this->storeRows($set);
        $storedRun = $this->legacyIds()['run_id'];

        // A second task, started and last reported in the same way, made now.
        $conversation = Conversation::create(['user_id' => (string) $this->owner->id, 'title' => 'now', 'channel' => 'telegram']);
        $run = AgentRun::create([
            'kind' => 'interactive',
            'user_id' => (string) $this->owner->id,
            'conversation_id' => $conversation->id,
            'end_state' => 'in_progress',
            'started_at' => Carbon::now()->subMinutes(10),
            'created_at' => Carbon::now()->subMinutes(10),
            'step_count' => 3,
        ]);
        $status = AgentRunStatusMessage::create([
            'run_id' => $run->id,
            'conversation_id' => $conversation->id,
            'channel' => 'telegram',
            'mode' => AgentRunStatusMessage::MODE_EDIT,
            'message_ref' => '4343',
            'messages_sent' => 1,
            'edits' => 2,
            'last_state' => 'working',
            'last_signature' => hash('sha256', 'now status'),
            'last_emitted_at' => Carbon::now()->subMinutes(5),
        ]);
        $this->assertNotSame($this->rowIds['AgentRunStatusMessage'], $status->id);

        Queue::fake([EmitRunProgressJob::class]);
        $this->assertSame(0, Artisan::call('llm-client:emit-run-progress'), 'the sweep ran');

        $pushed = Queue::pushed(EmitRunProgressJob::class)->map(fn (EmitRunProgressJob $job) => $job->runId)->values()->all();
        sort($pushed);
        $expected = [$storedRun, (string) $run->id];
        sort($expected);
        $this->assertSame($expected, $pushed, 'each run pushed once, the stored one included');
    }

    #[Test]
    #[DataProvider('idSets')]
    public function the_resume_events_listing_keeps_its_order(string $set): void
    {
        $this->storeRows($set);
        $runId = $this->legacyIds()['run_id'];
        $stored = $this->rowIds['AgentRunResumeEvent'];

        $log = app(ResumeEventLog::class);
        $log->record($runId, 'provider_retry_scheduled', 3, 2, ['reason' => 'timeout']);
        $log->record($runId, 'provider_retry_scheduled', 3, 3, ['reason' => 'timeout']);
        Carbon::setTestNow($this->legacyCaptureInstant()->addMinute());
        $log->record($runId, 'resume_started', 4, 1, ['from_step' => 4, 'mode' => 'sync']);

        $rows = DB::table('agent_run_resume_events')->where('run_id', $runId)->get();
        $this->assertCount(4, $rows);
        $later = (string) $rows->firstWhere('step_position', 4)->id;
        $tie = $rows->where('step_position', 3)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertContains($stored, $tie);
        foreach ($rows->where('step_position', 3) as $row) {
            $this->assertSame($this->legacyRow('agent_run_resume_events')['created_at'], (string) $row->created_at, 'precondition: the same stored time');
        }
        sort($tie, SORT_STRING);

        $listed = $this->actingAs($this->owner, 'api')
            ->getJson("/api/clarion-app/llm-client/agent-runs/{$runId}/resume-events")
            ->assertStatus(200)
            ->json('data');

        $this->assertSame(array_merge($tie, [$later]), array_column($listed, 'id'));
        $this->assertSame('resume_started', $listed[3]['kind'], 'the event written last is listed last');
    }

    #[Test]
    #[DataProvider('idSets')]
    public function a_stored_confirmation_token_goes_ahead_once_like_one_made_now(string $set): void
    {
        $this->storeRows($set);
        $this->bindToolExecutor();
        $session = $this->rowIds['McpSession'];
        $arguments = ['path' => ['contact' => 'fixture']];

        $stored = $this->callTool($session, $arguments + ['_confirmation_token' => $this->rowIds['McpConfirmationToken']]);
        $this->assertFalse($stored['isError'], 'the stored token is accepted');
        $this->assertSame(['deleted' => true], json_decode($stored['content'][0]['text'], true));
        Http::assertSentCount(1);
        $this->assertNotNull(DB::table('mcp_confirmation_tokens')->where('id', $this->rowIds['McpConfirmationToken'])->value('used_at'));

        $again = $this->callTool($session, $arguments + ['_confirmation_token' => $this->rowIds['McpConfirmationToken']]);
        $this->assertSame(['content' => [['type' => 'text', 'text' => 'Error: Confirmation token already used']], 'isError' => true], $again);
        Http::assertSentCount(1);

        // A token made now, in the same session, behaves the same.
        $asked = json_decode($this->callTool($session, $arguments)['content'][0]['text'], true);
        $this->assertTrue($asked['confirmation_required']);
        $this->assertFalse($this->callTool($session, $arguments + ['_confirmation_token' => $asked['confirmation_token']])['isError']);
        Http::assertSentCount(2);
        $this->assertSame(
            ['content' => [['type' => 'text', 'text' => 'Error: Confirmation token already used']], 'isError' => true],
            $this->callTool($session, $arguments + ['_confirmation_token' => $asked['confirmation_token']]),
        );
        Http::assertSentCount(2);
    }

    #[Test]
    #[DataProvider('idSets')]
    public function a_stored_tool_session_still_works_for_its_owner(string $set): void
    {
        $this->storeRows($set);
        $session = $this->rowIds['McpSession'];
        $before = (string) DB::table('mcp_sessions')->where('id', $session)->value('updated_at');
        Carbon::setTestNow($this->legacyCaptureInstant()->addSeconds(5));

        $this->actingAs($this->owner, 'api')
            ->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => []], ['Mcp-Session-Id' => $session])
            ->assertStatus(200)
            ->assertExactJson(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]);

        $this->assertNotSame($before, (string) DB::table('mcp_sessions')->where('id', $session)->value('updated_at'), 'the call refreshes the session');
        $this->assertSame(1, DB::table('mcp_sessions')->count(), 'no new session is made');
    }

    private function bindToolExecutor(): void
    {
        $registry = Mockery::mock(McpToolRegistry::class);
        $registry->shouldReceive('findTool')->with('contacts.destroy')->andReturn([
            'name' => 'contacts.destroy',
            'inputSchema' => [],
            '_meta' => [
                'operationId' => 'destroyContact',
                'method' => 'DELETE',
                'path' => '/clarion-app/contacts/contact/{contact}',
            ],
        ]);
        $validator = Mockery::mock(CallValidatorInterface::class);
        $validator->shouldReceive('validate')->andReturn(['status' => 'confirm', 'reason' => 'DELETE requests require user confirmation']);
        Http::fake(['*' => Http::response(['deleted' => true], 200)]);

        $this->app->instance(McpToolExecutor::class, new McpToolExecutor($registry, $validator, fn () => 'test-access-token'));
    }

    /** @return array<string, mixed> the tool result of a tools/call through POST mcp */
    private function callTool(string $session, array $arguments): array
    {
        return $this->actingAs($this->owner, 'api')
            ->postJson(self::ENDPOINT, [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => ['name' => 'contacts.destroy', 'arguments' => $arguments],
            ], ['Mcp-Session-Id' => $session])
            ->assertStatus(200)
            ->json('result');
    }
}
