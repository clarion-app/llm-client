<?php

namespace ClarionApp\LlmClient\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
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

    #[Test]
    #[DataProvider('recoverySweeps')]
    public function a_mutex_left_by_a_killed_run_lapses_within_minutes_and_a_live_run_is_still_refused(string $command): void
    {
        $event = $this->eventFor($command);
        $event->mutex->forget($event);

        $this->assertTrue($event->filtersPass($this->app), 'an idle sweep is due');

        // A run starts and is killed: its mutex is never released.
        $event->mutex->create($event);

        $this->assertFalse($event->filtersPass($this->app), 'a sweep still running is not started again');

        $this->travel(30)->seconds();
        $this->assertFalse($event->filtersPass($this->app), 'half a minute on, a live sweep is still not overlapped');

        $this->travel(90)->seconds();
        $this->assertTrue($event->filtersPass($this->app), 'two minutes on, the dead run\'s mutex has lapsed and the sweep runs');
    }
}
