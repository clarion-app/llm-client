<?php

namespace Tests\Unit\Upgrade;

use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The scheduled work this package registers stays what the Laravel 11 line
 * registered, recorded in tests/Fixtures/upgrade/schedule.json: the same
 * commands in the same order, each with the same cron expression, overlap
 * guard and its expiry, background flag and one-server flag.
 *
 * Read from the resolved Schedule, as `schedule:run` reads it, so a change
 * in when or whether the registration runs shows here too.
 */
class ScheduleRegistrationPinTest extends TestCase
{
    #[Test]
    public function every_scheduled_command_is_registered_as_it_was_on_laravel_11(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/upgrade/schedule.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (!preg_match("/^.*?'?artisan'?\\s+(llm-client:.*)$/", (string) $event->command, $match)) {
                continue;
            }
            $events[] = [
                'command' => $match[1],
                'expires_at' => $event->expiresAt,
                'expression' => $event->expression,
                'on_one_server' => $event->onOneServer,
                'run_in_background' => $event->runInBackground,
                'without_overlapping' => $event->withoutOverlapping,
            ];
        }

        $this->assertCount($fixture['event_count'], $events, 'as many scheduled llm-client commands as on Laravel 11');
        $this->assertSame($fixture['events'], $events, 'each scheduled command as registered on Laravel 11, in registration order');
    }
}
