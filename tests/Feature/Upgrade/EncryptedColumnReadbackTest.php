<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A value an encrypted column holds, encrypted by the Laravel 11 line with
 * the node's application key, still reads back as its plaintext through the
 * model: the server token, a tool server's credential (both replicated) and
 * a connection test's credential.
 *
 * The rows are inserted exactly as stored, ciphertext included, under the
 * key they were made with.
 */
class EncryptedColumnReadbackTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed>|null */
    private static ?array $fixture = null;

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return self::$fixture ??= json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/upgrade/encrypted-values.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.key', self::fixture()['app_key']);
        $app['config']->set('app.cipher', self::fixture()['cipher']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function columns(): array
    {
        $cases = [];
        foreach (self::fixture()['columns'] as $entry) {
            $cases[class_basename($entry['class']).'.'.$entry['column']] = [$entry['class'], $entry['column']];
        }

        return $cases;
    }

    #[Test]
    public function the_fixture_holds_the_three_encrypted_columns(): void
    {
        $this->assertSame(
            ['Server.token', 'McpClientServer.credential', 'McpClientConnectionTest.credential'],
            array_keys(self::columns()),
        );
    }

    #[Test]
    #[DataProvider('columns')]
    public function a_value_encrypted_on_laravel_11_reads_back_as_its_plaintext(string $class, string $column): void
    {
        $fixture = self::fixture();
        Carbon::setTestNow(Carbon::parse($fixture['capture_instant'], $fixture['capture_instant_timezone']));
        $this->insertRows();

        $entry = collect($fixture['columns'])->first(fn (array $e) => $e['class'] === $class && $e['column'] === $column);
        $this->assertSame($entry['ciphertext'], $entry['row'][$column], 'precondition: the stored row holds the ciphertext made on Laravel 11');
        $this->assertNotSame($entry['plaintext'], DB::table($entry['table'])->where('id', $entry['row']['id'])->value($column), 'precondition: stored encrypted');

        $model = $class::query()->findOrFail($entry['row']['id']);
        $this->assertSame($entry['plaintext'], $model->getAttribute($column));
    }

    /** The parent user, then each row exactly as stored, in the fixture's order. */
    private function insertRows(): void
    {
        $fixture = self::fixture();
        foreach ($fixture['parents'] as $parent) {
            DB::table($parent['table'])->insert($parent['row']);
        }
        foreach ($fixture['insert_order'] as $table) {
            foreach ($fixture['columns'] as $entry) {
                if ($entry['table'] === $table) {
                    DB::table($table)->insert($entry['row']);
                }
            }
        }
        $this->assertSame(['users', 'llm_servers', 'mcp_client_servers', 'mcp_client_connection_tests'], $fixture['insert_order']);
    }
}
