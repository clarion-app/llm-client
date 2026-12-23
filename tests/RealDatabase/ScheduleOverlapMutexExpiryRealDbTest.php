<?php

namespace Tests\RealDatabase;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A recovery sweep's overlap mutex, left by a scheduler process killed while
 * the sweep ran, lapses within a minute or two on MariaDB's cache_locks
 * table, the store a node keeps it in (CACHE_STORE=database), and a live run
 * is still refused. Whether it has lapsed is decided by the engine comparing
 * the lock row's expiration with the time asked, which SQLite cannot show.
 *
 * Checked through the real Schedule events and the real mutex, as the
 * scheduler's own `schedule:run` consults them.
 */
#[Group('real-db')]
class ScheduleOverlapMutexExpiryRealDbTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['cache_locks'];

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

    #[Test]
    #[DataProvider('recoverySweeps')]
    public function a_mutex_left_by_a_killed_run_lapses_within_minutes_on_cache_locks_and_a_live_run_is_still_refused(string $command): void
    {
        $this->assertReady();
        $this->useDatabaseCacheStore();

        $event = $this->eventFor($command);
        $event->mutex->forget($event);

        $this->assertTrue($event->filtersPass($this->app), 'an idle sweep is due');

        // A run starts and is killed: its mutex is never released.
        $event->mutex->create($event);
        $this->assertSame(1, DB::table('cache_locks')->count(), 'fixture sanity: the mutex is a row of cache_locks');

        $this->assertFalse($event->filtersPass($this->app), 'a sweep still running is not started again');

        $this->travel(30)->seconds();
        $this->assertFalse($event->filtersPass($this->app), 'half a minute on, a live sweep is still not overlapped');

        $this->travel(90)->seconds();
        $this->assertTrue($event->filtersPass($this->app), 'two minutes on, the dead run\'s mutex has lapsed and the sweep runs');
    }

    /**
     * The database store as the default one, as a node's CACHE_STORE makes
     * it, with the lock table the framework's cache migration creates.
     */
    private function useDatabaseCacheStore(): void
    {
        if (!Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }

        Cache::forgetDriver('database');
        config()->set('cache.default', 'database');

        $this->assertInstanceOf(DatabaseStore::class, Cache::store()->getStore(), 'fixture sanity: the database store is the default');
        $this->assertSame('mysql', Cache::store()->getStore()->getConnection()->getDriverName(), 'fixture sanity: the store is on the real engine');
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
}
