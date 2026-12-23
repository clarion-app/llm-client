<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use Tests\Support\ReplicatedPayloadsFixture;
use Tests\TestCase;

/**
 * What each replicated model publishes to the chain for a fixed row is the
 * same, column for column and value for value, as what the Laravel 11 line
 * published for it: a node on another framework line reads every payload
 * the same way. The hidden encrypted columns are never published.
 *
 * Rows are saved through Eloquent with replication on, in the fixture's
 * order (parents first), each under its fixed id and the fixture's frozen
 * clock, with a stand-in chain that records what is published.
 */
class ReplicatedPayloadGoldenTest extends TestCase
{
    use RefreshDatabase;
    use ReplicatedPayloadsFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow($this->payloadCaptureInstant());
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function every_replicated_model_has_a_fixture_entry_and_every_entry_a_model(): void
    {
        $fixture = array_keys($this->replicatedPayloads()['models']);
        sort($fixture);

        $this->assertSame($fixture, $this->bridgedModels());
        $this->assertSame(count($fixture), $this->replicatedPayloads()['model_count']);
    }

    #[Test]
    public function each_model_publishes_what_the_laravel_11_line_published(): void
    {
        $this->insertPayloadParents();
        $this->registerPayloadStreams();
        $chain = $this->recordingChain();
        config(['eloquent-multichain-bridge.disabled' => false]);

        $compared = 0;
        foreach ($this->payloadEntries() as $entry) {
            $name = $entry['name'];
            $class = $entry['class'];
            $attributes = $entry['attributes'];
            foreach ($entry['hiddenEncrypted'] as $column) {
                $attributes[$column] = $this->hiddenPlaintext($class, $column);
            }
            $before = count($chain->published);

            Str::createUuidsUsing(fn () => Uuid::fromString($entry['id']));
            try {
                $model = new $class();
                $model->forceFill($attributes)->save();
            } finally {
                Str::createUuidsNormally();
            }

            $this->assertSame($entry['id'], (string) $model->getKey(), "{$name} keeps its fixed id");
            $published = array_slice($chain->published, $before);
            $this->assertCount(1, $published, "{$name}: one publish for one created row");
            [$stream, $key, $value] = $published[0];
            $this->assertSame($entry['stream'], $stream, "{$name}: its stream");
            $this->assertSame($entry['id'], $key, "{$name}: published under its id");

            $decoded = json_decode((string) hex2bin($value), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(['tableName', 'tableData'], array_keys($decoded), "{$name}: the envelope");
            foreach ($entry['hiddenEncrypted'] as $column) {
                $this->assertArrayNotHasKey($column, $decoded['tableData'], "{$name}.{$column} is never published");
            }
            $this->assertSame($entry['tableName'], $decoded['tableName'], "{$name}: the table");
            $this->assertSame($this->canonicalJson($entry['tableData']), $this->canonicalJson($decoded['tableData']), "{$name}: the published row");
            $compared++;
        }

        $this->assertSame(26, $compared, 'every fixture payload is compared');
        $this->assertSame(
            ['ClarionApp\LlmClient\Models\McpClientServer' => ['credential'], 'ClarionApp\LlmClient\Models\Server' => ['token']],
            array_filter(array_map(fn (array $entry) => $entry['hiddenEncrypted'], $this->replicatedPayloads()['models'])),
            'the fixture lists the two hidden encrypted columns',
        );
    }
}
