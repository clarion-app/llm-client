<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\ApiManager;
use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\LlmClient\Jobs\ReindexOperationsJob;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use Dedoc\Scramble\ScrambleServiceProvider;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

/**
 * ReindexOperationsJob on strict MariaDB with text that is longer than the
 * operation_search_index columns it is written into.
 *
 * Strict mode refuses an over-long value (1406 Data too long) instead of
 * truncating it, and the job writes every row in one pass after truncating
 * the table, so one long value used to leave the whole index empty.
 *
 * Column limits (2026_06_19_000000 / _000001 / 2026_08_20_000000):
 * operation_id VARCHAR(255), package_name VARCHAR(255), summary VARCHAR(500),
 * method VARCHAR(10), path VARCHAR(1000), type VARCHAR(20),
 * searchable_text TEXT (65,535 bytes), prompt_content TEXT (65,535 bytes),
 * param_schema JSON (LONGTEXT).
 */
#[Group('real-db')]
class OperationIndexColumnLengthTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['operation_search_index'];

    private const LLM_CLIENT = '@clarion-app/llm-client';

    /** The process-wide catalogue the job reads, emptied before every app build. */
    private const CATALOGUE_STATICS = [
        [ApiManager::class, 'apiDocsCache', null],
        [ClarionPackageServiceProvider::class, 'packageOperations', []],
        [ClarionPackageServiceProvider::class, 'packageDescriptions', []],
        [ClarionPackageServiceProvider::class, 'customPrompts', []],
    ];

    protected function getPackageProviders($app): array
    {
        // Every app build starts from an empty catalogue, so only llm-client's
        // own provider registers a package and Scramble generates the real
        // description of its routes.
        self::resetCatalogue();

        return [LlmClientServiceProvider::class, ScrambleServiceProvider::class];
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::resetCatalogue();
    }

    /**
     * llm-client's own generated description has operations whose summary is
     * longer than 500 characters (Scramble takes a one-paragraph docblock
     * whole). The real job indexes all of them.
     */
    #[Test]
    public function the_real_description_with_summaries_over_500_characters_is_indexed(): void
    {
        $this->assertReady();

        $long = [];
        foreach (ClarionPackageServiceProvider::getPackageOperations(self::LLM_CLIENT) as $op) {
            if (mb_strlen($op['summary'] ?? '') > 500) {
                $long[$op['operationId']] = $op['summary'];
            }
        }
        $this->assertNotEmpty($long, 'fixture sanity: the generated description has summaries over 500 characters');
        $this->assertArrayHasKey('codingWorkspace.runCode', $long, 'fixture sanity: runCode is one of them');

        (new ReindexOperationsJob())->handle();

        $offered = ClarionPackageServiceProvider::getPackageOperations(self::LLM_CLIENT);
        $this->assertSame(
            count($offered),
            DB::table('operation_search_index')->where('type', 'operation')->count(),
            'one row per offered operation: the reindex completed',
        );

        foreach ($long as $operationId => $summary) {
            $row = DB::table('operation_search_index')->where('operation_id', $operationId)->first();
            $this->assertNotNull($row, "{$operationId} was indexed");
            $this->assertSame(500, mb_strlen($row->summary), "{$operationId}: summary cut to 500 characters");
            $this->assertSame(mb_substr($summary, 0, 500), $row->summary, "{$operationId}: summary is the first 500 characters");
            $this->assertStringStartsWith(
                $summary,
                $row->searchable_text,
                "{$operationId}: searchable_text keeps the whole summary",
            );
        }
    }

    /**
     * A catalogue whose descriptive text overflows every column it can reach:
     * multibyte text is cut on a character boundary, and an entry whose
     * identifier or prompt does not fit is skipped instead of failing the run.
     */
    #[Test]
    public function over_long_catalogue_text_is_cut_on_character_boundaries_or_skipped(): void
    {
        $this->assertReady();

        $package = '@clarion-app/length-probe';
        $longSummary = str_repeat('é模', 300);                   // 600 characters, 1,500 bytes
        $longDescription = str_repeat('ß報😀', 6000);            // 18,000 characters, 54,000 bytes
        $longParam = str_repeat('p', 12000);                     // 12,000 bytes
        $longIdPromptKey = str_repeat('i', 300);                 // prompt operation id > 255
        $hugePrompt = str_repeat('x', 70000);                    // > 65,535 bytes
        $longOperationId = 'lengthProbe.'.str_repeat('o', 300);  // > 255
        $longPath = '/api/clarion-app/length-probe/'.str_repeat('a', 1000); // > 1000
        $longPackage = '@clarion-app/'.str_repeat('n', 300);    // > 255

        $this->assertGreaterThan(65535, strlen($longSummary.' GET /api/clarion-app/length-probe/fits '.$longParam.' '.$longDescription), 'fixture sanity: searchable_text overflows TEXT');

        $operations = [
            ['operationId' => 'lengthProbe.fits', 'method' => 'get', 'path' => '/api/clarion-app/length-probe/fits', 'summary' => $longSummary,
                'parameters' => [['name' => $longParam, 'in' => 'query', 'schema' => ['type' => 'string']]]],
            ['operationId' => $longOperationId, 'method' => 'get', 'path' => '/api/clarion-app/length-probe/long-id', 'summary' => 'Long id'],
            ['operationId' => 'lengthProbe.longPath', 'method' => 'get', 'path' => $longPath, 'summary' => 'Long path'],
            ['operationId' => 'lengthProbe.longMethod', 'method' => 'customverb11', 'path' => '/api/clarion-app/length-probe/verb', 'summary' => 'Long method'], // > 10
        ];

        $paths = [];
        foreach ($operations as $op) {
            $paths[$op['path']][$op['method']] = array_filter([
                'operationId' => $op['operationId'],
                'summary' => $op['summary'],
                'parameters' => $op['parameters'] ?? null,
            ]);
        }

        $paths['/api/clarion-app/long-package/op']['get'] = ['operationId' => 'longPackage.op', 'summary' => 'Long package'];

        self::writeStatic(ClarionPackageServiceProvider::class, 'packageDescriptions', [
            $package => ['description' => $longDescription],
            $longPackage => ['description' => 'A package whose name does not fit'],
        ]);
        self::writeStatic(ClarionPackageServiceProvider::class, 'packageOperations', [
            $package => array_map(
                fn ($op) => ['operationId' => $op['operationId'], 'summary' => $op['summary']],
                $operations,
            ),
            $longPackage => [['operationId' => 'longPackage.op', 'summary' => 'Long package']],
        ]);
        self::writeStatic(ClarionPackageServiceProvider::class, 'customPrompts', [
            $package => [
                'tip' => 'Short prompt content',
                $longIdPromptKey => 'Prompt with a long key',
                'huge' => $hugePrompt,
            ],
            $longPackage => ['tip' => 'A prompt of a package whose name does not fit'],
        ]);
        self::writeStatic(ApiManager::class, 'apiDocsCache', ['paths' => $paths]);

        (new ReindexOperationsJob())->handle();

        $ids = DB::table('operation_search_index')->orderBy('operation_id')->pluck('operation_id')->all();
        $this->assertSame(
            ['length-probe_tip', 'lengthProbe.fits'],
            $ids,
            'the entries that fit are written; the over-long id, method, path, package, prompt id and prompt are skipped',
        );

        $row = DB::table('operation_search_index')->where('operation_id', 'lengthProbe.fits')->first();
        $this->assertSame(mb_substr($longSummary, 0, 500), $row->summary, 'summary: first 500 characters');
        $this->assertTrue(mb_check_encoding($row->searchable_text, 'UTF-8'), 'searchable_text: valid UTF-8');
        $this->assertLessThanOrEqual(65535, strlen($row->searchable_text), 'searchable_text: fits TEXT');
        $this->assertGreaterThan(65535 - 4, strlen($row->searchable_text), 'searchable_text: cut at the limit, not shortened further');
        $this->assertStringStartsWith($row->searchable_text, $longSummary.' GET /api/clarion-app/length-probe/fits '.$longParam.' '.$longDescription, 'searchable_text: a prefix of the composed text');

        // A prompt's summary ("short: key") is one character longer than its
        // id ("short_key"), so it cannot reach 500 characters while the id fits.
        $prompt = DB::table('operation_search_index')->where('operation_id', 'length-probe_tip')->first();
        $this->assertSame('length-probe: tip', $prompt->summary);
        $this->assertSame('Short prompt content', $prompt->prompt_content);
        $this->assertTrue(mb_check_encoding($prompt->searchable_text, 'UTF-8'), 'prompt searchable_text: valid UTF-8');
        $this->assertLessThanOrEqual(65535, strlen($prompt->searchable_text), 'prompt searchable_text: fits TEXT');
        $this->assertStringStartsWith($prompt->searchable_text, 'Short prompt content '.$longDescription, 'prompt searchable_text: a prefix of the composed text');
    }

    private static function resetCatalogue(): void
    {
        foreach (self::CATALOGUE_STATICS as [$class, $property, $empty]) {
            self::writeStatic($class, $property, $empty);
        }
    }

    private static function writeStatic(string $class, string $property, mixed $value): void
    {
        $reflected = (new ReflectionClass($class))->getProperty($property);
        $reflected->setAccessible(true);
        $reflected->setValue(null, $value);
    }
}
