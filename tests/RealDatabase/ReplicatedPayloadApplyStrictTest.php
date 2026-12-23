<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReplicatedPayloadsFixture;

/**
 * The payloads the Laravel 11 line published, applied through the bridge's
 * datastream:new-block on strict MariaDB, in the fixture's order (parents
 * first) so the foreign keys hold: each applicable payload inserts, then
 * updates, a row that its model shows exactly as published; strict mode
 * refuses rather than truncates, so a value that does not fit its column
 * fails here. The payloads the command refuses today are refused here too,
 * with nothing written, and so is the conversation, whose `character`
 * column the command's unquoted INSERT cannot name on MariaDB.
 */
#[Group('real-db')]
class ReplicatedPayloadApplyStrictTest extends RealDatabaseTestCase
{
    use ReplicatedPayloadsFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow($this->payloadCaptureInstant());
        $this->recordingChain();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function each_payload_applies_on_strict_mariadb_or_is_refused_as_today(): void
    {
        $this->assertReady();
        $this->assertStrictMode();
        $this->ensureUsersTable();
        $this->insertPayloadParents();

        $outcome = $this->applyEveryPayload(self::APPLY_REFUSED + self::APPLY_REFUSED_ON_MARIADB, 'mysql');

        $this->assertCount(17, $outcome['applied'], 'seventeen payloads apply');
    }

    private function assertStrictMode(): void
    {
        $mode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode, 'the session refuses over-long values');
    }

    private function ensureUsersTable(): void
    {
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }
}
