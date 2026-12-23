<?php

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reads tests/Fixtures/upgrade/legacy-ids.json: ids and stored rows that the
 * Laravel 11 line of this package made for the four records whose ids come
 * from the framework's generator, plus the parent rows they need.
 *
 * The parent ids (user, conversation, run) are whatever the fixture run got,
 * so tests read them from the file rather than naming them.
 */
trait LegacyIdsFixture
{
    /** @var array<string, mixed>|null */
    private static ?array $legacyIds = null;

    /** @return array<string, mixed> */
    private function legacyIds(): array
    {
        return self::$legacyIds ??= json_decode(
            (string) file_get_contents(dirname(__DIR__).'/Fixtures/upgrade/legacy-ids.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /** The frozen now() the fixture rows were stored under. */
    private function legacyCaptureInstant(): Carbon
    {
        $fixture = $this->legacyIds();

        return Carbon::parse($fixture['capture_instant'], $fixture['capture_instant_timezone']);
    }

    /** @return array<string, mixed> the stored row of one table, column => value */
    private function legacyRow(string $table): array
    {
        foreach ($this->legacyIds()['rows'] as $entry) {
            if ($entry['table'] === $table) {
                return $entry['row'];
            }
        }

        $this->fail("legacy-ids.json has no {$table} row");
    }

    /**
     * Insert the fixture rows as stored, parents first. $only limits the
     * tables; $ids maps a fixture id to the id to store instead, in every
     * column that holds it (a row's own id and the columns pointing at it).
     *
     * @param  list<string>|null  $only
     * @param  array<string, string>  $ids
     */
    private function insertLegacyRows(?array $only = null, array $ids = []): void
    {
        $fixture = $this->legacyIds();
        foreach ($fixture['insert_order'] as $table) {
            if ($only !== null && !in_array($table, $only, true)) {
                continue;
            }
            $row = $this->legacyRow($table);
            foreach ($row as $column => $value) {
                if (is_string($value) && isset($ids[$value])) {
                    $row[$column] = $ids[$value];
                }
            }
            DB::table($table)->insert($row);
        }
    }

    /** The first 48 bits of an id read as a COMB time: seconds since the epoch, in units of 10 µs. */
    private static function combSeconds(string $id): float
    {
        return hexdec(substr(str_replace('-', '', $id), 0, 12)) / 100000;
    }
}
