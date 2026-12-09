<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The usage-record source columns, as MySQL/MariaDB builds them from the
 * package's own migration, and that migration run against live rows written
 * under the schema that existed before it.
 *
 * The fast suite declares usage_records by hand on SQLite, which enforces
 * neither lengths nor nullability changes the way MariaDB does. Only the real
 * engine, on the harness's own ephemeral database, can show that relaxing
 * conversation_id from NOT NULL keeps every existing row and its index, that
 * the migration is safe to run twice, and that down() deletes no spend
 * record — leaving a source record with neither a conversation nor a source.
 *
 * Red until the migration exists: the three columns are absent and
 * conversation_id is still NOT NULL after the harness migrates.
 */
#[Group('real-db')]
class OneShotUsageRecordMigrationTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['usage_records'];

    private const MIGRATION = __DIR__.'/../../src/Migrations/2026_12_08_000000_add_source_to_usage_records_table.php';

    private const NEW_COLUMNS = ['source', 'server_id', 'server_name'];

    /** Index column lists the earlier migrations create; this one adds none. */
    private const PRE_FEATURE_INDEXES = [
        'id',
        'conversation_id',
        'user_id',
        'attempt_group_id',
        'user_id,created_at',
        'run_id',
        'agent_id',
        'task_budget_id',
    ];

    /** @return array<string, object> */
    private function columns(): array
    {
        $rows = DB::select(
            'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS '
            ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usage_records'"
        );

        $columns = [];
        foreach ($rows as $row) {
            $columns[$row->COLUMN_NAME] = $row;
        }

        return $columns;
    }

    /** @return list<string> comma-joined column list per index */
    private function indexes(): array
    {
        $rows = DB::select(
            'SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM INFORMATION_SCHEMA.STATISTICS '
            ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usage_records' GROUP BY INDEX_NAME"
        );

        return array_map(fn ($row) => (string) $row->cols, $rows);
    }

    private function createStatement(): string
    {
        $row = (array) DB::selectOne('SHOW CREATE TABLE usage_records');

        return (string) array_values($row)[1];
    }

    private function assertUuid(object $column, string $label): void
    {
        $this->assertContains($column->COLUMN_TYPE, ['char(36)', 'uuid'], "{$label} is a uuid column");
    }

    /** @return array<string, array<string, mixed>> id => row */
    private function rowsById(): array
    {
        $rows = [];
        foreach (DB::table('usage_records')->orderBy('id')->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    /** @param array<string, array<string, mixed>> $rows */
    private function withoutNewColumns(array $rows): array
    {
        return array_map(
            fn (array $row) => array_diff_key($row, array_flip(self::NEW_COLUMNS)),
            $rows
        );
    }

    /** A conversation record as code before this feature wrote it: every column filled. */
    private function legacyRow(int $n): array
    {
        return [
            'id' => (string) Str::uuid(),
            'conversation_id' => (string) Str::uuid(),
            'user_id' => (string) Str::uuid(),
            'attempt_group_id' => (string) Str::uuid(),
            'run_id' => (string) Str::uuid(),
            'agent_id' => "agent-{$n}",
            'input_tokens' => 100 + $n,
            'output_tokens' => 50 + $n,
            'total_tokens' => 150 + 2 * $n,
            'reused_input_tokens' => 10 + $n,
            'reused_input_estimated' => true,
            'reused_input_adjusted' => true,
            'input_estimated' => true,
            'output_estimated' => true,
            'model' => "legacy-model-{$n}",
            'provider_type' => 'openai',
            'co_member_tags' => json_encode(['tag-'.$n]),
            'model_price_id' => (string) Str::uuid(),
            'reused_input_cost' => '0.0000001000',
            'fresh_input_cost' => '0.0000020000',
            'output_cost' => '0.0000300000',
            'total_cost' => '0.0000321000',
            'cost_unpriced' => true,
            'cost_estimated' => true,
            'task_budget_id' => (string) Str::uuid(),
            'created_at' => sprintf('2026-11-%02d 10:00:00', $n),
        ];
    }

    #[Test]
    public function after_migration_the_source_columns_exist_and_conversation_id_is_nullable_and_still_indexed(): void
    {
        $this->assertReady();
        $columns = $this->columns();

        foreach (self::NEW_COLUMNS as $name) {
            $this->assertArrayHasKey($name, $columns, "usage_records.{$name} exists");
        }

        $this->assertUuid($columns['conversation_id'], 'usage_records.conversation_id');
        $this->assertSame('YES', $columns['conversation_id']->IS_NULLABLE, 'conversation_id is nullable');
        $this->assertContains('conversation_id', $this->indexes(), 'conversation_id keeps its index');

        $this->assertSame('varchar(64)', $columns['source']->COLUMN_TYPE);
        $this->assertSame('YES', $columns['source']->IS_NULLABLE);

        $this->assertUuid($columns['server_id'], 'usage_records.server_id');
        $this->assertSame('YES', $columns['server_id']->IS_NULLABLE);

        $this->assertSame('varchar(255)', $columns['server_name']->COLUMN_TYPE);
        $this->assertSame('YES', $columns['server_name']->IS_NULLABLE);

        $this->assertEqualsCanonicalizing(
            self::PRE_FEATURE_INDEXES,
            $this->indexes(),
            'the migration adds no index'
        );
    }

    #[Test]
    public function the_migration_relaxes_a_populated_pre_feature_table_without_changing_a_row_and_down_deletes_nothing(): void
    {
        $this->assertReady();

        $this->assertTrue(
            Schema::hasColumn('usage_records', 'source'),
            'the harness migrations added usage_records.source'
        );
        $this->assertSame(
            'YES',
            $this->columns()['conversation_id']->IS_NULLABLE,
            'the harness migrations relaxed usage_records.conversation_id'
        );

        $this->assertFileExists(self::MIGRATION, 'the migration file exists');
        $migration = require self::MIGRATION;

        $asHarnessBuilt = $this->createStatement();

        try {
            // Return the throwaway table to its pre-feature schema: the new
            // columns gone and conversation_id NOT NULL again. down() alone
            // leaves conversation_id nullable, so up()'s guard would skip the
            // relaxation and nothing would be proven.
            $migration->down();
            Schema::table('usage_records', function (Blueprint $table) {
                $table->uuid('conversation_id')->change();
            });

            $preFeature = $this->columns();
            foreach (self::NEW_COLUMNS as $name) {
                $this->assertArrayNotHasKey($name, $preFeature, "down() drops {$name}");
            }
            $this->assertSame('NO', $preFeature['conversation_id']->IS_NULLABLE, 'pre-feature conversation_id is NOT NULL');
            $this->assertContains('conversation_id', $this->indexes(), 'pre-feature conversation_id is indexed');
            $indexesBefore = $this->indexes();

            for ($n = 1; $n <= 3; $n++) {
                DB::table('usage_records')->insert($this->legacyRow($n));
            }
            $legacy = $this->rowsById();
            $this->assertCount(3, $legacy);
            foreach ($legacy as $id => $row) {
                foreach (array_keys($preFeature) as $name) {
                    $this->assertNotNull($row[$name], "legacy row {$id} has {$name} filled");
                }
            }

            $migration->up();

            $afterUp = $this->rowsById();
            $this->assertSame($legacy, $this->withoutNewColumns($afterUp), 'every legacy row is unchanged column for column');
            foreach ($afterUp as $id => $row) {
                foreach (self::NEW_COLUMNS as $name) {
                    $this->assertArrayHasKey($name, $row, "up() adds {$name}");
                    $this->assertNull($row[$name], "legacy row {$id} has {$name} NULL");
                }
            }
            $this->assertSame('YES', $this->columns()['conversation_id']->IS_NULLABLE, 'up() relaxes conversation_id on a populated table');
            $this->assertContains('conversation_id', $this->indexes(), 'conversation_id keeps its index');
            $this->assertEqualsCanonicalizing($indexesBefore, $this->indexes(), 'up() adds no index');

            $afterFirstUp = $this->createStatement();
            $migration->up();
            $this->assertSame($afterFirstUp, $this->createStatement(), 'a second up() changes the table definition not at all');
            $this->assertSame($afterUp, $this->rowsById(), 'a second up() changes no row');

            $sourceId = (string) Str::uuid();
            DB::table('usage_records')->insert([
                'id' => $sourceId,
                'conversation_id' => null,
                'user_id' => (string) Str::uuid(),
                'attempt_group_id' => (string) Str::uuid(),
                'source' => 'news-digest',
                'server_id' => (string) Str::uuid(),
                'server_name' => 'Local server',
                'model' => 'one-shot-model',
                'provider_type' => 'openai',
            ]);

            $migration->down();

            $afterDown = $this->rowsById();
            $this->assertCount(4, $afterDown, 'down() deletes no row');
            $this->assertSame($legacy, array_intersect_key($afterDown, $legacy), 'down() leaves every legacy row as it was');
            $this->assertSame('YES', $this->columns()['conversation_id']->IS_NULLABLE, 'down() leaves conversation_id nullable');
            $this->assertArrayHasKey($sourceId, $afterDown, 'the source row survives down()');
            $this->assertNull($afterDown[$sourceId]['conversation_id'], 'the source row has no conversation');
            $this->assertArrayNotHasKey('source', $afterDown[$sourceId], 'the source row has no source');
        } finally {
            $migration->up();
        }

        $this->assertSame($asHarnessBuilt, $this->createStatement(), 'the table is left as the harness built it');
    }
}
