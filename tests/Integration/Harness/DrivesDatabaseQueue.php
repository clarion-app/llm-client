<?php

namespace Tests\Integration\Harness;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * Drive the sweeps and the jobs they queue the way production does: the
 * command pushes onto a real database queue, and a real `queue:work --once`
 * takes one job off it. Nothing calls a handler directly.
 *
 * For use in an AssembledSystemTestCase.
 */
trait DrivesDatabaseQueue
{
    private bool $databaseQueueInUse = false;

    /** Swap whatever the journey faked for the real database queue (a `jobs` table in the in-memory database). */
    protected function useDatabaseQueue(): void
    {
        if ($this->databaseQueueInUse) {
            return;
        }
        $this->databaseQueueInUse = true;
        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        Queue::clearResolvedInstance('queue');
        foreach (['queue', 'queue.worker', 'queue.failer'] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        config([
            'queue.connections.database' => ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false],
            'queue.failed' => ['driver' => 'null'],
        ]);
    }

    /** Run $body with new work going to the database queue. */
    protected function onDatabaseQueue(callable $body): mixed
    {
        $this->useDatabaseQueue();
        $previous = config('queue.default');
        config(['queue.default' => 'database']);
        try {
            return $body();
        } finally {
            config(['queue.default' => $previous]);
        }
    }

    /**
     * An artisan command whose jobs go to the database queue. Returns what it printed.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function runCommandOnDatabaseQueue(string $command, array $arguments = []): string
    {
        return $this->onDatabaseQueue(function () use ($command, $arguments) {
            $this->assertSame(0, Artisan::call($command, $arguments), "{$command} ran");

            return trim(Artisan::output());
        });
    }

    /**
     * One real worker takes one job off the listed queues. With $inline the
     * work the job starts runs inline; otherwise what it dispatches goes back
     * onto the database queue.
     *
     * @return string what the worker printed
     */
    protected function workDatabaseQueueOnce(string $queues, bool $inline = true): string
    {
        $this->useDatabaseQueue();
        $previous = config('queue.default');
        config(['queue.default' => $inline ? 'sync' : 'database']);
        $this->app->forgetScopedInstances();
        try {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1, '--queue' => $queues]);

            return trim(Artisan::output());
        } finally {
            config(['queue.default' => $previous]);
        }
    }

    /**
     * Real workers take jobs off the listed queues, one at a time, until no job of $class is left on
     * the database queue (the queue also holds other work, such as progress updates, in its own order).
     *
     * @return string what the workers printed
     */
    protected function workDatabaseQueueUntilDone(string $class, string $queues, bool $inline = true, int $limit = 20): string
    {
        $printed = '';
        for ($turn = 0; $turn < $limit && $this->queuedJobs($class) > 0; $turn++) {
            $printed .= $this->workDatabaseQueueOnce($queues, $inline)."\n";
        }
        $this->assertSame(0, $this->queuedJobs($class), "the workers took every {$class} off the queue");

        return trim($printed);
    }

    /** Put a job object on the database queue, on the queue it names. */
    protected function pushToDatabaseQueue(object $job): void
    {
        $this->useDatabaseQueue();
        app('queue')->connection('database')->pushOn((string) ($job->queue ?? 'default'), $job);
    }

    /** How many jobs of a class are waiting on the database queue. */
    protected function queuedJobs(string $class): int
    {
        return Schema::hasTable('jobs')
            ? DB::table('jobs')->where('payload', 'like', '%'.class_basename($class).'%')->count()
            : 0;
    }
}
