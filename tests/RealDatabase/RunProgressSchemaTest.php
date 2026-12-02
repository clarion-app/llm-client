<?php

namespace Tests\RealDatabase;

use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase as FastSuiteTestCase;

/**
 * The run-progress schema as MySQL/MariaDB actually builds it, from the
 * package's own additive migration.
 *
 * The fast suite declares the same column and table by hand on SQLite, which
 * enforces neither string lengths nor most types. Only the real engine,
 * running the package's real migrations on the harness's own ephemeral
 * database, can show that the migration creates what the code assumes: the
 * sign-of-life column and the status-message table with their types,
 * nullability, defaults and indexes, room for every value the writers cut to
 * length, and microsecond precision on the timestamps the emission limits
 * compare.
 *
 * Red until the migration exists: neither agent_runs.last_alive_at nor
 * agent_run_status_messages is present, and AgentRunStatusMessage::cut() is
 * not defined.
 */
#[Group('real-db')]
class RunProgressSchemaTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['agent_runs', 'agent_run_status_messages'];

    private const TABLE = 'agent_run_status_messages';

    /** @return array<string, object> */
    private function columns(string $table): array
    {
        $rows = DB::select(
            'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );

        $columns = [];
        foreach ($rows as $row) {
            $columns[$row->COLUMN_NAME] = $row;
        }

        return $columns;
    }

    /** @return array<string, bool> index column list => unique */
    private function indexes(string $table): array
    {
        $rows = DB::select(
            'SELECT INDEX_NAME, MIN(NON_UNIQUE) AS non_unique, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? GROUP BY INDEX_NAME',
            [$table]
        );

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[(string) $row->cols] = ((int) $row->non_unique) === 0;
        }

        return $indexes;
    }

    /** Coarse type family so MariaDB and SQLite spellings can be compared. */
    private static function family(string $type): string
    {
        $type = strtolower(preg_replace('/\(.*$/', '', trim($type)) ?? '');
        $type = trim(str_replace('unsigned', '', $type));

        return match (true) {
            in_array($type, ['varchar', 'char', 'uuid', 'string'], true) => 'string',
            in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'], true) => 'int',
            in_array($type, ['timestamp', 'datetime'], true) => 'datetime',
            in_array($type, ['text', 'longtext', 'mediumtext', 'json'], true) => 'text',
            default => $type,
        };
    }

    /**
     * The columns the fast suite's hand-declared schema gives these tables,
     * read from a throwaway in-memory SQLite connection that the fast suite's
     * own schema declaration is run against.
     *
     * @return array{agent_runs: array<string, array>, status: array<string, array>}
     */
    private function handDeclared(): array
    {
        config()->set('database.connections.twin', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $previous = config('database.default');
        config()->set('database.default', 'twin');
        DB::purge('twin');

        try {
            $declare = new \ReflectionMethod(FastSuiteTestCase::class, 'defineDatabaseMigrations');
            $double = new class('declare') extends FastSuiteTestCase {
            };
            $declare->invoke($double);

            $read = static function (string $table): array {
                $out = [];
                foreach (Schema::connection('twin')->getColumns($table) as $column) {
                    $out[$column['name']] = $column;
                }

                return $out;
            };

            return [
                'agent_runs' => $read('agent_runs'),
                'status' => Schema::connection('twin')->hasTable(self::TABLE) ? $read(self::TABLE) : [],
                'status_indexes' => Schema::connection('twin')->hasTable(self::TABLE)
                    ? array_map(static fn (array $i) => ['columns' => implode(',', $i['columns']), 'unique' => $i['unique']], Schema::connection('twin')->getIndexes(self::TABLE))
                    : [],
            ];
        } finally {
            config()->set('database.default', $previous);
            DB::purge('twin');
        }
    }

    // ---------------------------------------------------------------
    // (a) the migration matches the hand-declared twin, and has its indexes
    // ---------------------------------------------------------------

    #[Test]
    public function agent_runs_has_last_alive_at_as_a_nullable_microsecond_timestamp(): void
    {
        $this->assertReady();
        $columns = $this->columns('agent_runs');

        $this->assertArrayHasKey('last_alive_at', $columns, 'agent_runs.last_alive_at exists');
        $this->assertSame('timestamp(6)', $columns['last_alive_at']->COLUMN_TYPE);
        $this->assertSame('YES', $columns['last_alive_at']->IS_NULLABLE);
    }

    #[Test]
    public function the_status_message_table_has_its_columns_and_indexes(): void
    {
        $this->assertReady();
        $columns = $this->columns(self::TABLE);

        $this->assertEqualsCanonicalizing(
            [
                'id', 'run_id', 'conversation_id', 'channel', 'mode', 'message_ref', 'messages_sent', 'edits',
                'last_state', 'last_signature', 'last_emitted_at', 'last_refreshed_at', 'consecutive_edit_failures',
                'failures', 'last_failure_reason', 'last_failure_at', 'claim_token', 'claimed_until', 'finalized_at',
                'created_at', 'updated_at',
            ],
            array_keys($columns),
            'exactly the data model section 2 columns'
        );

        $this->assertContains($columns['id']->COLUMN_TYPE, ['char(36)', 'uuid']);
        $this->assertContains($columns['run_id']->COLUMN_TYPE, ['char(36)', 'uuid']);
        $this->assertContains($columns['conversation_id']->COLUMN_TYPE, ['char(36)', 'uuid']);
        $this->assertContains($columns['claim_token']->COLUMN_TYPE, ['char(36)', 'uuid']);
        $this->assertSame('varchar(50)', $columns['channel']->COLUMN_TYPE);
        $this->assertSame('varchar(8)', $columns['mode']->COLUMN_TYPE);
        $this->assertSame('varchar(255)', $columns['message_ref']->COLUMN_TYPE);
        $this->assertSame('varchar(32)', $columns['last_state']->COLUMN_TYPE);
        $this->assertSame('char(64)', $columns['last_signature']->COLUMN_TYPE);
        $this->assertSame('varchar(512)', $columns['last_failure_reason']->COLUMN_TYPE);
        $this->assertMatchesRegularExpression('/^smallint(\(\d+\))? unsigned$/', $columns['messages_sent']->COLUMN_TYPE);
        $this->assertMatchesRegularExpression('/^int(\(\d+\))? unsigned$/', $columns['edits']->COLUMN_TYPE);
        $this->assertMatchesRegularExpression('/^tinyint(\(\d+\))? unsigned$/', $columns['consecutive_edit_failures']->COLUMN_TYPE);
        $this->assertMatchesRegularExpression('/^int(\(\d+\))? unsigned$/', $columns['failures']->COLUMN_TYPE);
        foreach (['last_emitted_at', 'last_refreshed_at', 'last_failure_at', 'claimed_until', 'finalized_at', 'created_at', 'updated_at'] as $name) {
            $this->assertSame('timestamp(6)', $columns[$name]->COLUMN_TYPE, "{$name} keeps microseconds");
        }

        foreach (['id', 'run_id', 'conversation_id', 'channel', 'mode', 'messages_sent', 'edits', 'consecutive_edit_failures', 'failures'] as $name) {
            $this->assertSame('NO', $columns[$name]->IS_NULLABLE, "{$name} is not null");
        }
        foreach (['message_ref', 'last_state', 'last_signature', 'last_emitted_at', 'last_refreshed_at', 'last_failure_reason', 'last_failure_at', 'claim_token', 'claimed_until', 'finalized_at'] as $name) {
            $this->assertSame('YES', $columns[$name]->IS_NULLABLE, "{$name} is nullable");
        }
        foreach (['messages_sent', 'edits', 'consecutive_edit_failures', 'failures'] as $name) {
            $this->assertContains((string) $columns[$name]->COLUMN_DEFAULT, ['0', "'0'"], "{$name} defaults to 0");
        }

        $indexes = $this->indexes(self::TABLE);
        $this->assertTrue($indexes['run_id'] ?? false, 'run_id is unique');
        $this->assertArrayHasKey('finalized_at,claimed_until', $indexes, 'the sweep index');
        $this->assertArrayHasKey('conversation_id', $indexes, 'the conversation index');
    }

    #[Test]
    public function the_migration_matches_the_hand_declared_schema_column_for_column(): void
    {
        $this->assertReady();
        $twin = $this->handDeclared();

        $realRuns = $this->columns('agent_runs');
        $this->assertArrayHasKey('last_alive_at', $twin['agent_runs'], 'the hand-declared agent_runs has last_alive_at');
        $this->assertSame(
            self::family($realRuns['last_alive_at']->DATA_TYPE),
            self::family($twin['agent_runs']['last_alive_at']['type_name']),
            'last_alive_at type family'
        );
        $this->assertSame('YES' === $realRuns['last_alive_at']->IS_NULLABLE, (bool) $twin['agent_runs']['last_alive_at']['nullable'], 'last_alive_at nullability');

        $real = $this->columns(self::TABLE);
        $this->assertNotEmpty($twin['status'], 'the hand-declared schema has agent_run_status_messages');
        $this->assertEqualsCanonicalizing(array_keys($real), array_keys($twin['status']), 'the same columns');

        foreach ($real as $name => $column) {
            $declared = $twin['status'][$name];
            $this->assertSame(self::family($column->DATA_TYPE), self::family($declared['type_name']), "{$name} type family");
            $this->assertSame($column->IS_NULLABLE === 'YES', (bool) $declared['nullable'], "{$name} nullability");
            $realDefault = $column->COLUMN_DEFAULT === null ? null : trim((string) $column->COLUMN_DEFAULT, "'");
            $declaredDefault = $declared['default'] === null ? null : trim((string) $declared['default'], "'");
            $this->assertSame($realDefault === 'NULL' ? null : $realDefault, $declaredDefault === 'NULL' ? null : $declaredDefault, "{$name} default");
        }

        $declaredIndexes = [];
        foreach ($twin['status_indexes'] as $index) {
            $declaredIndexes[$index['columns']] = (bool) $index['unique'];
        }
        $realIndexes = $this->indexes(self::TABLE);
        unset($realIndexes['id'], $declaredIndexes['id']); // the primary key
        $this->assertSame(array_keys($realIndexes), array_keys($declaredIndexes), 'the same secondary indexes');
        $this->assertSame($realIndexes['run_id'] ?? null, $declaredIndexes['run_id'] ?? null, 'run_id is unique in both');
    }

    // ---------------------------------------------------------------
    // (b) over-length values are cut by the production cut, not refused
    // ---------------------------------------------------------------

    /** @return array<string, mixed> */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid(),
            'run_id' => (string) Str::uuid(),
            'conversation_id' => (string) Str::uuid(),
            'channel' => 'telegram',
            'mode' => 'edit',
            'created_at' => '2026-12-01 09:00:00.000001',
            'updated_at' => '2026-12-01 09:00:00.000001',
        ], $overrides);
    }

    #[Test]
    public function over_length_multibyte_values_written_through_the_production_cut_fit_strict_mariadb(): void
    {
        $this->assertReady();

        $reason = str_repeat('é界', 1500); // 3000 characters
        $ref = str_repeat('ü', 300);
        $channel = str_repeat('c', 80);
        $state = str_repeat('s', 60);

        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert($this->row([
            'id' => $id,
            'channel' => AgentRunStatusMessage::cut($channel, AgentRunStatusMessage::CHANNEL_MAX),
            'message_ref' => AgentRunStatusMessage::cut($ref, AgentRunStatusMessage::MESSAGE_REF_MAX),
            'last_state' => AgentRunStatusMessage::cut($state, AgentRunStatusMessage::STATE_MAX),
            'last_failure_reason' => AgentRunStatusMessage::cut($reason, AgentRunStatusMessage::FAILURE_REASON_MAX),
        ]));

        $stored = DB::table(self::TABLE)->where('id', $id)->first();
        $this->assertSame(512, mb_strlen((string) $stored->last_failure_reason), 'the 3000-character reason is stored as 512');
        $this->assertSame(255, mb_strlen((string) $stored->message_ref), 'the 300-character ref is stored as 255');
        $this->assertSame(50, mb_strlen((string) $stored->channel), 'the over-length channel is stored as 50');
        $this->assertSame(32, mb_strlen((string) $stored->last_state), 'the over-length state is stored as 32');
        $this->assertSame(mb_substr($reason, 0, 512), (string) $stored->last_failure_reason, 'the cut keeps the leading characters');
    }

    #[Test]
    public function an_uncut_over_length_value_is_refused_by_the_real_engine(): void
    {
        $this->assertReady();

        $this->expectException(QueryException::class);
        DB::table(self::TABLE)->insert($this->row(['last_failure_reason' => str_repeat('é界', 1500)]));
    }

    // ---------------------------------------------------------------
    // (c) microseconds survive
    // ---------------------------------------------------------------

    #[Test]
    public function microseconds_survive_on_the_progress_timestamps(): void
    {
        $this->assertReady();
        $runId = (string) Str::uuid();

        DB::table('agent_runs')->insert([
            'id' => $runId,
            'kind' => 'interactive',
            'user_id' => (string) Str::uuid(),
            'end_state' => 'in_progress',
            'started_at' => '2026-12-01 09:00:00.000001',
            'created_at' => '2026-12-01 09:00:00.000001',
            'last_alive_at' => '2026-12-01 09:04:30.654321',
        ]);
        $this->assertSame('2026-12-01 09:04:30.654321', (string) DB::table('agent_runs')->where('id', $runId)->value('last_alive_at'));

        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert($this->row([
            'id' => $id,
            'last_emitted_at' => '2026-12-01 09:01:00.123456',
            'claimed_until' => '2026-12-01 09:02:00.987654',
        ]));
        $stored = DB::table(self::TABLE)->where('id', $id)->first();
        $this->assertSame('2026-12-01 09:01:00.123456', (string) $stored->last_emitted_at);
        $this->assertSame('2026-12-01 09:02:00.987654', (string) $stored->claimed_until);

        // A Carbon bound through Eloquent keeps its fraction too (spec 132's binding defect).
        $bound = Carbon::parse('2026-12-01 10:00:00.246802');
        DB::table(self::TABLE)->where('id', $id)->update(['last_emitted_at' => $bound->format('Y-m-d H:i:s.u')]);
        $this->assertSame('2026-12-01 10:00:00.246802', (string) DB::table(self::TABLE)->where('id', $id)->value('last_emitted_at'));
    }

    // ---------------------------------------------------------------
    // (d) one row per run
    // ---------------------------------------------------------------

    #[Test]
    public function a_second_row_for_the_same_run_is_refused_and_insert_or_ignore_returns_zero(): void
    {
        $this->assertReady();
        $runId = (string) Str::uuid();

        DB::table(self::TABLE)->insert($this->row(['run_id' => $runId]));

        $this->assertSame(0, DB::table(self::TABLE)->insertOrIgnore($this->row(['run_id' => $runId])), 'insertOrIgnore reports no row added');
        $this->assertSame(1, DB::table(self::TABLE)->where('run_id', $runId)->count());

        try {
            DB::table(self::TABLE)->insert($this->row(['run_id' => $runId]));
            $this->fail('a second status row for the same run must be refused');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Duplicate', $e->getMessage());
        }
    }
}
