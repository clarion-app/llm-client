<?php

namespace Tests\Unit\Resume;

use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The fast suite's consensus_requests, as Tests\TestCase builds it in
 * SQLite and Schema reports it back, carries the finish lease's three
 * columns with the migration's nullability and default. The fast suite
 * declares the table by hand, so a column added only to the migration
 * leaves every fast test running against the old shape.
 */
class HandDeclaredConsensusLeaseSchemaTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function columns(): array
    {
        $columns = [];
        foreach (Schema::getColumns('consensus_requests') as $column) {
            $columns[$column['name']] = $column;
        }

        return $columns;
    }

    #[Test]
    public function the_three_finish_lease_columns_exist(): void
    {
        foreach (['finish_holder', 'finish_lease_expires_at', 'finish_attempts'] as $name) {
            $this->assertTrue(Schema::hasColumn('consensus_requests', $name), "consensus_requests.{$name}");
        }
    }

    #[Test]
    public function the_holder_and_the_lease_expiry_are_nullable(): void
    {
        $columns = $this->columns();

        $this->assertArrayHasKey('finish_holder', $columns);
        $this->assertArrayHasKey('finish_lease_expires_at', $columns);
        $this->assertTrue($columns['finish_holder']['nullable'], 'finish_holder is nullable');
        $this->assertTrue($columns['finish_lease_expires_at']['nullable'], 'finish_lease_expires_at is nullable');
    }

    #[Test]
    public function the_attempt_counter_is_not_null_and_defaults_to_zero(): void
    {
        $columns = $this->columns();

        $this->assertArrayHasKey('finish_attempts', $columns);
        $this->assertFalse($columns['finish_attempts']['nullable'], 'finish_attempts is not null');
        $this->assertContains((string) $columns['finish_attempts']['default'], ['0', "'0'"], 'finish_attempts defaults to 0');
    }
}
