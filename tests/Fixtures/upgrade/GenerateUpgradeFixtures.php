<?php

namespace Tests\Fixtures\upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\AgentRunResumeEvent;
use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\McpConfirmationToken;
use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Services\McpSessionManager;
use ClarionApp\LlmClient\Services\ResumeEventLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Writes the JSON fixtures in this directory, which record what the Laravel 11
 * line of this package generates and stores, so tests can check that a later
 * framework line still reads and treats the same data the same way.
 *
 * This is not a test: the file name does not end in Test.php, so
 * `phpunit tests/` never collects it. Run it by path, on the Laravel 11
 * harness only, and never to make a failing test pass:
 *
 *     vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php
 *
 * Each method writes one file, with sorted keys and pretty printing so that
 * a regenerated file diffs cleanly. Everything runs on the test application's
 * own in-memory SQLite database.
 */
class GenerateUpgradeFixtures extends TestCase
{
    use RefreshDatabase;

    /** The frozen now() the stored rows' timestamps are made under. */
    private const CAPTURE_INSTANT = '2026-12-22 12:34:56.123456';

    /** How many ids to keep per kind, each made by the model's own newUniqueId(). */
    private const IDS_PER_KIND = 5;

    /** Seconds a confirmation token lives, as McpToolExecutor gives it by default. */
    private const TOKEN_EXPIRY_SECONDS = 300;

    /** The four models whose ids come from the framework's HasUuids generator. */
    private const KINDS = [
        'AgentRunResumeEvent' => AgentRunResumeEvent::class,
        'AgentRunStatusMessage' => AgentRunStatusMessage::class,
        'McpConfirmationToken' => McpConfirmationToken::class,
        'McpSession' => McpSession::class,
    ];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * legacy-ids.json: per kind, ids made by the model's own newUniqueId()
     * with the wall-clock instant each was made at, and one row of each kind
     * created through Eloquent, read back exactly as stored. The parent rows
     * those rows need (a user, a conversation, an in-progress run) come first,
     * in insert order. The token's session is the fixture session, and both
     * belong to the fixture user.
     */
    #[Test]
    public function legacy_ids(): void
    {
        $ids = [];
        foreach (self::KINDS as $kind => $class) {
            $ids[$kind] = $this->generatedIds($class);
        }

        Carbon::setTestNow(Carbon::parse(self::CAPTURE_INSTANT, 'UTC'));
        $now = Carbon::now();

        $user = new User();
        $user->forceFill([
            'name' => 'Fixture User',
            'email' => 'fixture-user@example.test',
            'password' => '$2y$04$fixturefixturefixturefixtureOu5u2Yf7yJm3bQe1sQ8o2u5c1G',
        ])->save();

        $conversation = Conversation::create([
            'user_id' => $user->id,
            'title' => 'Fixture conversation',
            'channel' => 'telegram',
        ]);

        $run = AgentRun::create([
            'kind' => 'interactive',
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'end_state' => 'in_progress',
            'started_at' => $now->copy()->subMinutes(10),
            'created_at' => $now->copy()->subMinutes(10),
            'step_count' => 3,
        ]);

        $session = app(McpSessionManager::class)->createSession(
            $user->id,
            '2025-03-26',
            'fixture-client',
            '1.0.0',
            ['tools' => ['listChanged' => false]],
        );

        $token = McpConfirmationToken::create([
            'session_id' => $session->id,
            'tool_name' => 'contacts.destroy',
            'arguments_hash' => hash('sha256', '{"path":{"contact":"fixture"}}'),
            'arguments_snapshot' => ['path' => ['contact' => 'fixture']],
            'expires_at' => $now->copy()->addSeconds(self::TOKEN_EXPIRY_SECONDS),
        ]);

        app(ResumeEventLog::class)->record($run->id, 'resume_started', 3, 1, ['from_step' => 3, 'mode' => 'sync']);
        $event = AgentRunResumeEvent::where('run_id', $run->id)->sole();

        $status = AgentRunStatusMessage::create([
            'run_id' => $run->id,
            'conversation_id' => $conversation->id,
            'channel' => 'telegram',
            'mode' => AgentRunStatusMessage::MODE_EDIT,
            'message_ref' => '4242',
            'messages_sent' => 1,
            'edits' => 2,
            'last_state' => 'working',
            'last_signature' => hash('sha256', 'fixture status'),
            'last_emitted_at' => $now->copy()->subMinutes(5),
        ]);

        $rowIds = [
            'AgentRunResumeEvent' => $event->id,
            'AgentRunStatusMessage' => $status->id,
            'McpConfirmationToken' => $token->id,
            'McpSession' => $session->id,
        ];

        $rows = [
            $this->storedRow('users', $user->id, null),
            $this->storedRow('conversations', $conversation->id, null),
            $this->storedRow('agent_runs', $run->id, null),
            $this->storedRow('mcp_sessions', $session->id, 'McpSession'),
            $this->storedRow('mcp_confirmation_tokens', $token->id, 'McpConfirmationToken'),
            $this->storedRow('agent_run_resume_events', $event->id, 'AgentRunResumeEvent'),
            $this->storedRow('agent_run_status_messages', $status->id, 'AgentRunStatusMessage'),
        ];

        $stored = array_column(array_column($rows, 'row'), null, 'id');
        $this->assertSame($session->id, $stored[$token->id]['session_id'], 'the token belongs to the fixture session');
        $this->assertSame($user->id, $stored[$session->id]['user_id'], 'the session belongs to the fixture user');
        $this->assertSame($user->id, $stored[$run->id]['user_id'], 'the run belongs to the fixture user');
        $this->assertSame($run->id, $stored[$event->id]['run_id'], 'the event is the fixture run\'s');
        $this->assertSame($run->id, $stored[$status->id]['run_id'], 'the status message is the fixture run\'s');

        $kinds = [];
        foreach (self::KINDS as $kind => $class) {
            $this->assertOrderedUuid($rowIds[$kind], microtime(true), 60.0, "{$kind} row id");
            $kinds[$kind] = [
                'class' => $class,
                'table' => (new $class())->getTable(),
                'ids' => $ids[$kind],
                'row_id' => $rowIds[$kind],
            ];
        }

        $this->writeFixture('legacy-ids.json', [
            'captured_on' => ['laravel' => app()->version(), 'php' => PHP_VERSION],
            'capture_instant' => self::CAPTURE_INSTANT,
            'capture_instant_timezone' => 'UTC',
            'token_expiry_seconds' => self::TOKEN_EXPIRY_SECONDS,
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'run_id' => $run->id,
            'kinds' => $kinds,
            'insert_order' => array_column($rows, 'table'),
            'rows' => $rows,
        ]);
    }

    /**
     * Ids from the model's own newUniqueId(), each with the wall-clock time it
     * was made at. Neither the framework's id generator nor its time prefix
     * reads Carbon's test clock, so these are real times.
     *
     * @param class-string<Model> $class
     * @return list<array{id: string, made_at: string, comb_time: string}>
     */
    private function generatedIds(string $class): array
    {
        $ids = [];
        for ($i = 0; $i < self::IDS_PER_KIND; $i++) {
            $id = (new $class())->newUniqueId();
            $madeAt = microtime(true);
            $this->assertOrderedUuid($id, $madeAt, 2.0, "{$class} id {$i}");

            $ids[] = [
                'id' => $id,
                'made_at' => $this->utc($madeAt),
                'comb_time' => $this->utc($this->combSeconds($id)),
            ];
            usleep(1000);
        }

        return $ids;
    }

    /**
     * Version nibble 4, RFC 4122 variant, and a first 48 bits that read as a
     * time in units of 10 µs within the given number of seconds of $around.
     */
    private function assertOrderedUuid(string $id, float $around, float $within, string $what): void
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id) !== 1) {
            throw new RuntimeException("{$what} {$id} is not a version-4 RFC 4122 UUID.");
        }

        $offset = abs($this->combSeconds($id) - $around);
        if ($offset > $within) {
            throw new RuntimeException("{$what} {$id}: its time prefix is {$offset} s from the time it was made.");
        }
    }

    /** The first 48 bits of a COMB id, read as seconds since the epoch. */
    private function combSeconds(string $id): float
    {
        return hexdec(substr(str_replace('-', '', $id), 0, 12)) / 100000;
    }

    private function utc(float $seconds): string
    {
        return Carbon::createFromFormat('U.u', sprintf('%.6F', $seconds), 'UTC')->format('Y-m-d H:i:s.u');
    }

    /**
     * One row as the database holds it, column by column.
     *
     * @return array{table: string, kind: ?string, row: array<string, mixed>}
     */
    private function storedRow(string $table, string $id, ?string $kind): array
    {
        $row = DB::table($table)->where('id', $id)->sole();

        return ['table' => $table, 'kind' => $kind, 'row' => (array) $row];
    }

    private function writeFixture(string $file, array $data): void
    {
        $json = json_encode($this->sortKeys($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        file_put_contents(__DIR__.'/'.$file, $json."\n");

        $this->assertFileExists(__DIR__.'/'.$file);
    }

    private function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($entry) => $this->sortKeys($entry), $value);
    }
}
