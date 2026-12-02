<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The consensus finish lease's three columns and index, as MySQL/MariaDB
 * builds them from the package's own additive migration.
 *
 * The fast suite declares consensus_requests by hand on SQLite, which
 * enforces neither types nor microsecond precision. Only the real engine,
 * running the package's real migrations on the harness's own ephemeral
 * database, can show that the migration creates what the code assumes,
 * that it is safe to run twice, and that its down() removes exactly what
 * up() added and nothing else.
 *
 * Red until the migration exists: the columns, the index and the file are
 * all absent.
 */
#[Group('real-db')]
class ConsensusFinishLeaseSchemaTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['consensus_requests'];

    private const MIGRATION = __DIR__.'/../../src/Migrations/2026_12_02_000000_add_finish_lease_to_consensus_requests.php';

    private const NEW_COLUMNS = ['finish_holder', 'finish_lease_expires_at', 'finish_attempts'];

    private const INDEX = 'consensus_requests_finish_lease_index';

    /** @return array<string, object> */
    private function columns(): array
    {
        $rows = DB::select(
            'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS '
            ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consensus_requests'"
        );

        $columns = [];
        foreach ($rows as $row) {
            $columns[$row->COLUMN_NAME] = $row;
        }

        return $columns;
    }

    /** @return array<string, string> index name => comma-joined column list */
    private function indexes(): array
    {
        $rows = DB::select(
            'SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM INFORMATION_SCHEMA.STATISTICS '
            ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consensus_requests' GROUP BY INDEX_NAME"
        );

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[(string) $row->INDEX_NAME] = (string) $row->cols;
        }

        return $indexes;
    }

    private function createStatement(): string
    {
        $row = (array) DB::selectOne('SHOW CREATE TABLE consensus_requests');

        return (string) ($row['Create Table'] ?? '');
    }

    /** @return array<string, mixed> a request row with every required column */
    private function baseRow(array $overrides = []): array
    {
        return $overrides + [
            'id' => (string) Str::uuid(),
            'conversation_id' => (string) Str::uuid(),
            'owner_user_id' => (string) Str::uuid(),
            'question' => 'What is the answer?',
            'dispatched_count' => 3,
            'status' => 'in_progress',
            'started_at' => '2026-12-02 09:00:00.000001',
        ];
    }

    #[Test]
    public function the_three_columns_exist_with_their_types_nullability_and_default(): void
    {
        $this->assertReady();
        $columns = $this->columns();

        foreach (self::NEW_COLUMNS as $name) {
            $this->assertArrayHasKey($name, $columns, "consensus_requests.{$name} exists");
        }

        $this->assertContains($columns['finish_holder']->COLUMN_TYPE, ['char(36)', 'uuid'], 'finish_holder is a uuid column');
        $this->assertSame('YES', $columns['finish_holder']->IS_NULLABLE, 'finish_holder is nullable');

        $this->assertSame('timestamp(6)', $columns['finish_lease_expires_at']->COLUMN_TYPE);
        $this->assertSame('YES', $columns['finish_lease_expires_at']->IS_NULLABLE, 'finish_lease_expires_at is nullable');

        $this->assertMatchesRegularExpression(
            '/^tinyint(\(\d+\))? unsigned$/',
            (string) $columns['finish_attempts']->COLUMN_TYPE,
            'finish_attempts is an unsigned tinyint'
        );
        $this->assertSame('NO', $columns['finish_attempts']->IS_NULLABLE, 'finish_attempts is not null');
        $this->assertContains((string) $columns['finish_attempts']->COLUMN_DEFAULT, ['0', "'0'"], 'finish_attempts defaults to 0');
    }

    #[Test]
    public function the_finish_lease_index_covers_status_and_the_lease_expiry(): void
    {
        $this->assertReady();

        $indexes = $this->indexes();

        $this->assertArrayHasKey(self::INDEX, $indexes, 'the finish lease index exists');
        $this->assertSame('status,finish_lease_expires_at', $indexes[self::INDEX]);
    }

    #[Test]
    public function finish_lease_expires_at_keeps_microseconds_on_a_round_trip(): void
    {
        $this->assertReady();
        $this->assertTrue(Schema::hasColumn('consensus_requests', 'finish_lease_expires_at'), 'precondition: the column exists');
        $id = (string) Str::uuid();

        DB::table('consensus_requests')->insert($this->baseRow([
            'id' => $id,
            'finish_lease_expires_at' => '2026-12-02 09:05:00.123456',
        ]));

        $stored = DB::table('consensus_requests')->where('id', $id)->value('finish_lease_expires_at');

        $this->assertSame('2026-12-02 09:05:00.123456', (string) $stored, 'microseconds survive');
    }

    #[Test]
    public function a_new_request_row_starts_with_no_holder_no_lease_and_zero_attempts(): void
    {
        $this->assertReady();
        $this->assertTrue(Schema::hasColumn('consensus_requests', 'finish_attempts'), 'precondition: the column exists');
        $id = (string) Str::uuid();

        DB::table('consensus_requests')->insert($this->baseRow(['id' => $id]));

        $row = DB::table('consensus_requests')->where('id', $id)->first();
        $this->assertNull($row->finish_holder);
        $this->assertNull($row->finish_lease_expires_at);
        $this->assertSame(0, (int) $row->finish_attempts);
    }

    #[Test]
    public function up_twice_is_a_no_op_and_down_removes_exactly_what_up_added(): void
    {
        $this->assertReady();
        $this->assertFileExists(self::MIGRATION, 'the migration file exists');
        $migration = require self::MIGRATION;

        $withLease = $this->createStatement();
        $columnsWithLease = array_keys($this->columns());

        try {
            // Reverse the harness's own run to reach the table as it was
            // before this migration.
            $migration->down();
            $before = $this->createStatement();
            $columnsBefore = array_keys($this->columns());

            foreach (self::NEW_COLUMNS as $name) {
                $this->assertFalse(Schema::hasColumn('consensus_requests', $name), "down() drops {$name}");
            }
            $this->assertArrayNotHasKey(self::INDEX, $this->indexes(), 'down() drops the index');
            $this->assertEqualsCanonicalizing(
                array_values(array_diff($columnsWithLease, self::NEW_COLUMNS)),
                $columnsBefore,
                'down() leaves every pre-existing column'
            );

            $migration->up();
            $this->assertSame($withLease, $this->createStatement(), 'up() restores the table as the harness built it');

            $migration->up();
            $this->assertSame($withLease, $this->createStatement(), 'a second up() changes nothing');

            $migration->down();
            $this->assertSame($before, $this->createStatement(), 'down() after up() returns the table to its earlier definition');
        } finally {
            $migration->up();
        }

        $this->assertSame($withLease, $this->createStatement(), 'the table is left as it was found');
    }
}
