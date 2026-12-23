<?php

namespace Tests\Support;

use ClarionApp\EloquentMultiChainBridge\Commands\NewBlock;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\MultiChain\Facades\MultiChain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Reads tests/Fixtures/upgrade/replicated-payloads.json, what the Laravel 11
 * line of this package publishes to the chain for one fixed row of every
 * replicated model, and replays those payloads through the bridge's own
 * receiving command, datastream:new-block, as another node applies them.
 *
 * Used by the payload, apply and strict-database apply tests, so the three
 * read the same fixture and compare in the same way.
 */
trait ReplicatedPayloadsFixture
{
    /** @var array<string, mixed>|null */
    private static ?array $replicatedPayloads = null;

    /** @var array<string, mixed>|null */
    private static ?array $encryptedValues = null;

    /**
     * The replicated models whose payload the receiving command refuses
     * today, on every engine, with what it throws (class, the driver error
     * a QueryException wraps, the message). A JSON array or object in the
     * payload (an array or vector cast) reaches the raw INSERT as a PHP
     * array or object, which the driver cannot bind. The command lives in
     * another package; when it learns to apply these, this list must shrink.
     *
     * @var array<string, array{0: class-string<Throwable>, 1: class-string<Throwable>|null, 2: string}>
     */
    private const APPLY_REFUSED = [
        'CodingProject' => [QueryException::class, \ErrorException::class, 'Array to string conversion'],
        'Message' => [\Error::class, null, 'Object of class stdClass could not be converted to string'],
        'EpisodicMemory' => [QueryException::class, \ErrorException::class, 'Array to string conversion'],
        'DeclarativeMemory' => [QueryException::class, \ErrorException::class, 'Array to string conversion'],
        'FeedbackExtractionLog' => [QueryException::class, \ErrorException::class, 'Array to string conversion'],
        'EvalCaseVersion' => [QueryException::class, \ErrorException::class, 'Array to string conversion'],
        'McpClientServer' => [QueryException::class, \ErrorException::class, 'Array to string conversion'],
        'ReductionStep' => [QueryException::class, \ErrorException::class, 'Array to string conversion'],
    ];

    /**
     * Refused on MariaDB only: the command does not quote column names, and
     * conversations has a column named `character`, a reserved word there.
     *
     * @var array<string, array{0: class-string<Throwable>, 1: class-string<Throwable>|null, 2: string}>
     */
    private const APPLY_REFUSED_ON_MARIADB = [
        'Conversation' => [
            QueryException::class,
            \PDOException::class,
            "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use near 'character, user_id, is_processing, channel, provider_override, ended_at, agen...' at line 1",
        ],
    ];

    /**
     * Apply every fixture payload in order: each one either applies and
     * reads back as published, or is refused as $refused says.
     *
     * @param array<string, array{0: class-string<Throwable>, 1: class-string<Throwable>|null, 2: string}> $refused
     * @return array{applied: list<string>, refused: list<string>}
     */
    private function applyEveryPayload(array $refused, string $connection): array
    {
        $outcome = ['applied' => [], 'refused' => []];
        foreach ($this->payloadEntries() as $entry) {
            if (isset($refused[$entry['name']])) {
                $this->assertPayloadRefused($entry, $refused[$entry['name']], $connection);
                $outcome['refused'][] = $entry['name'];
            } else {
                $this->assertPayloadApplies($entry);
                $outcome['applied'][] = $entry['name'];
            }
        }

        $listed = array_keys($refused);
        sort($listed);
        $tried = $outcome['refused'];
        sort($tried);
        $this->assertSame($listed, $tried, 'every listed refusal is a fixture model');
        $this->assertCount(26, array_merge($outcome['applied'], $outcome['refused']), 'every payload is tried');

        return $outcome;
    }

    /** Columns an applied row is edited in, first one present wins; else updated_at. */
    private const EDITABLE_COLUMNS = ['name', 'title', 'raw_definition', 'capability_name', 'pattern_key'];

    /** @return array<string, mixed> */
    private function replicatedPayloads(): array
    {
        return self::$replicatedPayloads ??= self::readUpgradeFixture('replicated-payloads.json');
    }

    /** @return array<string, mixed> */
    private function encryptedValues(): array
    {
        return self::$encryptedValues ??= self::readUpgradeFixture('encrypted-values.json');
    }

    /** @return array<string, mixed> */
    private static function readUpgradeFixture(string $file): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__).'/Fixtures/upgrade/'.$file),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /** The frozen now() the payloads were made under. */
    private function payloadCaptureInstant(): Carbon
    {
        $fixture = $this->replicatedPayloads();

        return Carbon::parse($fixture['capture_instant'], $fixture['capture_instant_timezone']);
    }

    /**
     * The fixture entries in insert order (parents first).
     *
     * @return list<array<string, mixed>> each with 'class' added
     */
    private function payloadEntries(): array
    {
        $fixture = $this->replicatedPayloads();
        $entries = [];
        foreach ($fixture['insert_order'] as $class) {
            if ($class === 'users') {
                continue;
            }
            $this->assertArrayHasKey($class, $fixture['models'], "the insert order names {$class}, which has a fixture entry");
            $entries[] = $fixture['models'][$class] + ['class' => $class];
        }
        $this->assertCount(count($fixture['models']), $entries, 'the insert order names every fixture entry once');

        return $entries;
    }

    /**
     * The models under src/Models that use the replication bridge, found by
     * reflection.
     *
     * @return list<class-string<Model>>
     */
    private function bridgedModels(): array
    {
        $models = [];
        foreach (glob(dirname(__DIR__, 2).'/src/Models/*.php') as $file) {
            $class = 'ClarionApp\\LlmClient\\Models\\'.basename($file, '.php');
            if (!class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            if (in_array(EloquentMultiChainBridge::class, class_uses_recursive($class), true)) {
                $models[] = $class;
            }
        }
        sort($models);

        return $models;
    }

    /** The user rows the payloads point at, inserted as stored. */
    private function insertPayloadParents(): void
    {
        foreach ($this->replicatedPayloads()['parents']['rows'] as $entry) {
            DB::table($entry['table'])->insert($entry['row']);
        }
    }

    /**
     * The fixed plaintext a hidden encrypted column was set to when the
     * payload was made (the column is never published, but the row needs it).
     */
    private function hiddenPlaintext(string $class, string $column): string
    {
        foreach ($this->encryptedValues()['columns'] as $entry) {
            if ($entry['class'] === $class && $entry['column'] === $column) {
                return $entry['plaintext'];
            }
        }

        $this->fail("encrypted-values.json has no plaintext for {$class}.{$column}");
    }

    /**
     * One stream registration per class, as the bridge looks it up, in a
     * table made here when the schema has none.
     */
    private function registerPayloadStreams(): void
    {
        if (!Schema::hasTable('data_stream_registries')) {
            Schema::create('data_stream_registries', function ($table) {
                $table->uuid('id')->primary();
                $table->timestamps();
                $table->softDeletes();
                $table->uuid('data_stream');
                $table->string('class_name');
            });
        }

        $i = 0;
        foreach ($this->replicatedPayloads()['streams'] as $class => $stream) {
            DB::table('data_stream_registries')->insert([
                'id' => sprintf('d5000158-0000-4000-8000-%012d', ++$i),
                'data_stream' => $stream,
                'class_name' => $class,
                'created_at' => '2026-12-22 12:34:56',
                'updated_at' => '2026-12-22 12:34:56',
            ]);
        }
    }

    /** A stand-in for the chain service that records each publish as [stream, key, value]. */
    private function recordingChain(): object
    {
        $chain = new class {
            /** @var list<array{0: string, 1: string, 2: string}> */
            public array $published = [];

            public function publish($stream, $key, $value)
            {
                $this->published[] = [$stream, $key, $value];

                return 'fixture-txid-'.count($this->published);
            }

            public function liststreams($stream)
            {
                return [['name' => $stream]];
            }

            public function __call($method, $arguments)
            {
                throw new RuntimeException("The chain stand-in was asked for {$method}.");
            }
        };

        MultiChain::swap($chain);

        return $chain;
    }

    /**
     * Apply one published payload (the JSON the bridge encoded, before hex)
     * the way a receiving node does: a block whose one item carries the
     * payload hex-encoded, handed to datastream:new-block.
     */
    private function applyPayload(string $json): int
    {
        Artisan::registerCommand($this->app->make(NewBlock::class));
        $block = ['vout' => [['items' => [['data' => bin2hex($json)]]]]];

        return Artisan::call('datastream:new-block', ['data' => json_encode($block, JSON_THROW_ON_ERROR)]);
    }

    /**
     * The column an applied row is edited in for the update pass, and the
     * value it is given.
     *
     * @return array{0: string, 1: string}
     */
    private function editFor(array $tableData): array
    {
        foreach (self::EDITABLE_COLUMNS as $column) {
            if (is_string($tableData[$column] ?? null)) {
                return [$column, $tableData[$column].' (edited on another node)'];
            }
        }

        return ['updated_at', '2026-12-22 13:34:56'];
    }

    /**
     * Apply the entry's payload to an absent row, read it back through its
     * model and compare with the published data; then apply it again with
     * one column changed (the row is now present, so it is updated) and
     * compare again.
     */
    private function assertPayloadApplies(array $entry): void
    {
        $name = $entry['name'];
        $class = $entry['class'];
        $id = $entry['id'];
        $table = $entry['tableName'];

        $this->assertSame(0, DB::table($table)->where('id', $id)->count(), "{$name}: precondition, the row is absent");
        $this->assertSame(0, $this->applyPayload($entry['publishedJson']), "{$name}: the block is applied");
        $this->assertSame(1, DB::table($table)->where('id', $id)->count(), "{$name}: the row is inserted");
        $this->assertSame(
            $this->canonicalJson($entry['tableData']),
            $this->canonicalJson($this->readBack($class, $id, array_keys($entry['tableData']))),
            "{$name}: the inserted row reads back as published",
        );

        [$column, $value] = $this->editFor($entry['tableData']);
        $edited = json_decode($entry['publishedJson'], true, 512, JSON_THROW_ON_ERROR);
        $edited['tableData'][$column] = $value;
        $this->assertSame(0, $this->applyPayload(json_encode($edited, JSON_THROW_ON_ERROR)), "{$name}: the edited block is applied");
        $this->assertSame(1, DB::table($table)->where('id', $id)->count(), "{$name}: the row is updated, not duplicated");
        $this->assertSame(
            $this->canonicalJson(array_replace($entry['tableData'], [$column => $value])),
            $this->canonicalJson($this->readBack($class, $id, array_keys($entry['tableData']))),
            "{$name}: the updated row reads back with {$column} changed and nothing else",
        );
    }

    /**
     * Apply the entry's payload and see the receiving command refuse it as it
     * does today, with nothing written.
     *
     * @param array{0: class-string<Throwable>, 1: class-string<Throwable>|null, 2: string} $expected
     */
    private function assertPayloadRefused(array $entry, array $expected, string $connection): void
    {
        $name = $entry['name'];
        $table = $entry['tableName'];
        [$class, $cause, $message] = $expected;

        $this->assertSame(0, DB::table($table)->where('id', $entry['id'])->count(), "{$name}: precondition, the row is absent");
        $thrown = null;
        try {
            $this->applyPayload($entry['publishedJson']);
        } catch (Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, "{$name}: the receiving command refuses the payload today");
        $this->assertSame($class, get_class($thrown), "{$name}: what it throws");
        if ($thrown instanceof QueryException) {
            $this->assertSame($cause, get_class($thrown->getPrevious()), "{$name}: the driver's error");
            $this->assertSame($message, $thrown->getPrevious()->getMessage(), "{$name}: the driver's message");
            $this->assertSame($connection, $thrown->getConnectionName(), "{$name}: on this connection");
            $this->assertStringStartsWith("INSERT INTO {$table} (", $thrown->getSql(), "{$name}: refused at the insert");
            $details = $this->connectionDetailsInMessage($connection);
            $this->assertStringStartsWith("{$message} (Connection: {$connection}{$details}, SQL: INSERT INTO {$table} (", $thrown->getMessage(), "{$name}: the message");
        } else {
            $this->assertNull($cause, "{$name}: thrown directly");
            $this->assertNull($thrown->getPrevious(), "{$name}: with no cause");
            $this->assertSame($message, $thrown->getMessage(), "{$name}: the message");
        }
        $this->assertSame(0, DB::table($table)->where('id', $entry['id'])->count(), "{$name}: nothing is written");
    }

    /**
     * What the framework writes about the connection between its name and
     * the SQL in a query exception's message. Laravel 11 writes nothing
     * there. Laravel 13 writes the connection's own details, read here from
     * that connection's configuration: the database alone on SQLite, and
     * on other drivers the socket, or else the host and port, before it.
     */
    private function connectionDetailsInMessage(string $connection): string
    {
        if ((int) explode('.', Application::VERSION)[0] < 13) {
            return '';
        }

        $config = DB::connection($connection)->getConfig();
        $segments = [];
        if (($config['driver'] ?? '') !== 'sqlite') {
            if (!empty($config['unix_socket'])) {
                $segments[] = 'Socket: '.$config['unix_socket'];
            } else {
                $host = $config['host'] ?? '';
                $segments[] = 'Host: '.(is_array($host) ? implode(', ', $host) : $host);
                $segments[] = 'Port: '.($config['port'] ?? '');
            }
        }
        $segments[] = 'Database: '.($config['database'] ?? '');

        return ', '.implode(', ', $segments);
    }

    /**
     * The row as its model shows it (soft-deleted rows included), limited
     * to the published columns.
     *
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private function readBack(string $class, string $id, array $columns): array
    {
        /** @var Model $model */
        $model = $class::withoutGlobalScopes()->findOrFail($id);
        $shown = $model->toArray();
        foreach ($columns as $column) {
            $this->assertArrayHasKey($column, $shown, class_basename($class).": {$column} reads back");
        }

        return array_intersect_key($shown, array_flip($columns));
    }

    /** JSON text with keys sorted at every depth, for comparing decoded payloads. */
    private function canonicalJson(mixed $value): string
    {
        return json_encode(self::sortedKeys($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($item) => self::sortedKeys($item), $value);
    }
}
