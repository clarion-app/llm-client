<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Services\McpSessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * POST mcp: a session id works only for the user it belongs to. Another
 * signed-in user who sends it, or an id derived from it, as Mcp-Session-Id
 * gets the same "valid session required" error as with no session at all,
 * for every method that needs a session, and the session is neither
 * refreshed nor ended. This holds whatever generator made the session's id.
 */
class McpSessionGuessTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/clarion-app/llm-client/mcp';

    private User $owner;

    private User $stranger;

    private McpSession $session;

    private string $createdStamp;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:34:56', 'UTC'));

        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
        $this->session = app(McpSessionManager::class)->createSession((string) $this->owner->id, '2025-03-26', 'owner-client', '1.0.0', []);
        $this->createdStamp = (string) DB::table('mcp_sessions')->where('id', $this->session->id)->value('updated_at');

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function sessionMethods(): array
    {
        $methods = [
            'ping' => [],
            'tools/list' => [],
            'tools/call' => ['name' => 'contacts.destroy', 'arguments' => ['path' => ['contact' => 'contact-1']]],
            'prompts/list' => [],
            'prompts/get' => ['name' => 'a-prompt'],
            'resources/list' => [],
            'resources/templates/list' => [],
            'resources/read' => ['uri' => 'clarion://resource'],
        ];

        $sets = [];
        foreach ($methods as $method => $params) {
            $sets["{$method}, the owner's real session id"] = [$method, $params, 'real'];
            $sets["{$method}, an id derived from it"] = [$method, $params, 'derived'];
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('sessionMethods')]
    public function another_users_session_id_is_refused_and_the_session_is_left_alone(string $method, array $params, string $variant): void
    {
        $sessionId = $variant === 'real' ? $this->session->id : self::derived($this->session->id);

        $response = $this->actingAs($this->stranger, 'api')->postJson(
            self::ENDPOINT,
            ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params],
            ['Mcp-Session-Id' => $sessionId],
        );

        $response->assertStatus(200);
        $response->assertExactJson([
            'jsonrpc' => '2.0',
            'id' => 7,
            'error' => ['code' => -32600, 'message' => 'Invalid Request: Valid Mcp-Session-Id header required'],
        ]);
        $row = DB::table('mcp_sessions')->where('id', $this->session->id)->first();
        $this->assertSame($this->createdStamp, (string) $row->updated_at, 'the session is not refreshed');
        $this->assertNull($row->deleted_at, 'the session is not ended');
        $this->assertSame(1, DB::table('mcp_sessions')->count(), 'no session is made for the stranger');
    }

    #[Test]
    public function the_owner_sending_the_same_id_is_answered_and_refreshes_the_session(): void
    {
        $response = $this->actingAs($this->owner, 'api')->postJson(
            self::ENDPOINT,
            ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping', 'params' => []],
            ['Mcp-Session-Id' => $this->session->id],
        );

        $response->assertStatus(200);
        $response->assertExactJson(['jsonrpc' => '2.0', 'id' => 7, 'result' => []]);
        $updated = (string) DB::table('mcp_sessions')->where('id', $this->session->id)->value('updated_at');
        $this->assertNotSame($this->createdStamp, $updated, 'the owner\'s call refreshes the session');
    }

    /** The same id with its last hex digit moved by one: the same first 48 bits. */
    private static function derived(string $id): string
    {
        return substr($id, 0, -1).dechex((hexdec(substr($id, -1)) + 1) % 16);
    }
}
