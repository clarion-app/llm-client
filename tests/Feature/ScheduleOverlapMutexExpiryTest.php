<?php

namespace ClarionApp\LlmClient\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A scheduler process killed while a recovery sweep runs leaves that sweep's
 * overlap mutex in the shared cache. With the framework's default expiry (a
 * day) every later `schedule:run` skips the sweep for a day, so interrupted
 * tasks would wait that long. The sweeps that recover work must let a mutex
 * left by a dead run lapse within a minute or two, and must still refuse to
 * overlap a live run.
 *
 * Checked through the real Schedule events and the real mutex, as the
 * scheduler's own `schedule:run` consults them.
 */
class ScheduleOverlapMutexExpiryTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function recoverySweeps(): array
    {
        return [
            'the resume sweep' => ['llm-client:resume-interrupted-runs'],
            'the expired-question sweep' => ['llm-client:resolve-expired-questions'],
            'the progress sweep' => ['llm-client:emit-run-progress'],
            'the abandonment sweep' => ['llm-client:resolve-abandoned-runs'],
            'the stalled-delegation sweep' => ['llm-client:resolve-stalled-delegations'],
            'the stalled-managed-task sweep' => ['llm-client:resolve-stalled-managed-tasks'],
            'the stalled-sequence-run sweep' => ['llm-client:resolve-stalled-sequence-runs'],
            'the stalled-eval-run sweep' => ['llm-client:resolve-stalled-eval-runs'],
            'the abandoned-reservation sweep' => ['llm-client:release-abandoned-reservations'],
            'the idle-conversation sweep' => ['llm-client:end-idle-conversations'],
        ];
    }

    private function eventFor(string $command): Event
    {
        foreach (app(Schedule::class)->events() as $event) {
            if ($event instanceof Event && str_contains((string) $event->command, $command)) {
                return $event;
            }
        }
        $this->fail("{$command} is not on the schedule");
    }

    /**
     * The array store, testbench's default and a store no node keeps the
     * scheduler's mutexes in, answers differently on each framework line.
     * On Laravel 11 the scheduler asks the lock by trying to take it, so an
     * expired array-store mutex lapses like any other. On Laravel 13 it asks
     * the lock whether it is held, and the array lock answers from its stored
     * owner without looking at the expiry, so an expired mutex counts as held
     * for as long as the process lives. The stores nodes use (the node-store
     * test below and the real-database test) lapse on every line; this test
     * records what the array store does on each, so a change on either line
     * shows up here.
     */
    #[Test]
    #[DataProvider('recoverySweeps')]
    public function array_store_mutex_quirk(string $command): void
    {
        $this->assertInstanceOf(
            \Illuminate\Cache\ArrayStore::class,
            Cache::store()->getStore(),
            'fixture sanity: the array store is the default',
        );

        $event = $this->eventFor($command);
        $event->mutex->forget($event);

        $this->assertTrue($event->filtersPass($this->app), 'an idle sweep is due');

        // A run starts and is killed: its mutex is never released.
        $event->mutex->create($event);

        $this->assertFalse($event->filtersPass($this->app), 'a sweep still running is not started again');

        $this->travel(30)->seconds();
        $this->assertFalse($event->filtersPass($this->app), 'half a minute on, a live sweep is still not overlapped');

        $this->travel(90)->seconds();
        if ((int) explode('.', Application::VERSION)[0] >= 12) {
            $this->assertFalse($event->filtersPass($this->app), 'after Laravel 11: two minutes on, the expired array-store mutex still counts as held and the sweep is skipped');
        } else {
            $this->assertTrue($event->filtersPass($this->app), 'Laravel 11: two minutes on, the dead run\'s array-store mutex has lapsed and the sweep runs');
        }
    }

    /** The temporary directory the file store keeps its mutexes in, removed after the test. */
    private ?string $fileStorePath = null;

    protected function tearDown(): void
    {
        if ($this->fileStorePath !== null) {
            File::deleteDirectory($this->fileStorePath);
            $this->fileStorePath = null;
        }

        parent::tearDown();
    }

    /**
     * Each recovery sweep on each cache store a node keeps the scheduler's
     * mutexes in: the database store (CACHE_STORE=database, its cache_locks
     * table) and the file store.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function recoverySweepsOnNodeStores(): array
    {
        $sets = [];
        foreach (['database', 'file'] as $store) {
            foreach (self::recoverySweeps() as $name => [$command]) {
                $sets["{$name} on the {$store} store"] = [$store, $command];
            }
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('recoverySweepsOnNodeStores')]
    public function on_a_node_cache_store_a_mutex_left_by_a_killed_run_lapses_within_minutes_and_a_live_run_is_still_refused(string $store, string $command): void
    {
        $this->useCacheStore($store);

        $event = $this->eventFor($command);
        $event->mutex->forget($event);

        $this->assertTrue($event->filtersPass($this->app), 'an idle sweep is due');

        // A run starts and is killed: its mutex is never released.
        $event->mutex->create($event);
        $this->assertMutexHeldIn($store);

        $this->assertFalse($event->filtersPass($this->app), 'a sweep still running is not started again');

        $this->travel(30)->seconds();
        $this->assertFalse($event->filtersPass($this->app), 'half a minute on, a live sweep is still not overlapped');

        $this->travel(90)->seconds();
        $this->assertTrue($event->filtersPass($this->app), 'two minutes on, the dead run\'s mutex has lapsed and the sweep runs');
    }

    private function assertMutexHeldIn(string $store): void
    {
        if ($store === 'database') {
            $this->assertSame(1, DB::table('cache_locks')->count(), 'fixture sanity: the mutex is a row of cache_locks');
        } else {
            $this->assertNotEmpty(File::allFiles($this->fileStorePath), 'fixture sanity: the mutex is a file of the file store');
        }
    }

    /**
     * Makes the given store the default one, as a node's CACHE_STORE does:
     * the scheduler's mutex reads the default store each time it is asked.
     */
    private function useCacheStore(string $store): void
    {
        if ($store === 'database') {
            // The tables the framework's cache migration creates.
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        } else {
            $this->fileStorePath = storage_path('framework/cache/schedule-mutex-'.bin2hex(random_bytes(8)));
            File::ensureDirectoryExists($this->fileStorePath);
            config()->set('cache.stores.file.path', $this->fileStorePath);
            config()->set('cache.stores.file.lock_path', $this->fileStorePath);
        }

        Cache::forgetDriver($store);
        config()->set('cache.default', $store);

        $this->assertInstanceOf(
            $store === 'database' ? \Illuminate\Cache\DatabaseStore::class : \Illuminate\Cache\FileStore::class,
            Cache::store()->getStore(),
            "fixture sanity: the {$store} store is the default",
        );
    }
}
