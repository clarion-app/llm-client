<?php

namespace Tests\RealProcess;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * S0: the harness proves itself before any situation relies on it.
 *
 * Everything here goes through real processes: a web front, real queue
 * workers, a cron loop that starts a fresh schedule:run per tick, and the
 * model stand-in. Nothing runs a job or handler in this process.
 */
#[Group('real-process')]
class HarnessSelfTest extends RealProcessTestCase
{
    private const ALL = [
        'web',
        'worker:http',
        'worker:default',
        'worker:delegation-batches#1',
        'worker:delegation-batches#2',
        'cron',
    ];

    #[Test]
    public function the_harness_controls_real_processes_and_stand_ins(): void
    {
        $this->assertReady();

        $this->live->start(...self::ALL);
        $groups = $this->live->processGroups();
        $this->assertCount(count(self::ALL), $groups, 'every named process has its own recorded process group');
        $this->assertCount(count(self::ALL), array_unique($groups), 'no two processes share a group');

        // 1. SIGKILL a worker: it is gone; restart it: it takes a job.
        $defaultPid = $this->live->pid('worker:default');
        $this->live->kill('worker:default', SIGKILL);
        $this->live->waitUntil(
            fn () => !$this->processExists($defaultPid),
            10,
            'worker:default is gone after SIGKILL'
        );
        $this->assertFalse($this->live->isRunning('worker:default'));

        $this->live->restart('worker:default');
        $this->assertNotSame($defaultPid, $this->live->pid('worker:default'), 'a new process, not the killed one');
        $probe = $this->live->dispatchProbeJob('default');
        $this->live->waitUntil(
            fn () => $this->live->probeTaken($probe),
            30,
            'the restarted worker:default takes a queued job'
        );

        // 2. The model stand-in refuses connections while down and comes back on the same port.
        $port = (int) parse_url($this->model->url(), PHP_URL_PORT);
        $this->assertTrue($this->accepts($port), 'the stand-in answers before the outage');
        $this->model->stopFor(3);
        $this->live->waitUntil(
            fn () => !$this->accepts($port),
            3,
            'connections to the model stand-in are refused during the outage'
        );
        $this->live->waitUntil(
            fn () => $this->accepts($port),
            15,
            'connections to the model stand-in are accepted again on the same port'
        );
        $this->assertSame($port, (int) parse_url($this->model->url(), PHP_URL_PORT));
        $outages = $this->model->outages();
        $this->assertCount(1, $outages);
        $this->assertGreaterThanOrEqual(3, $outages[0]['up_at'] - $outages[0]['down_at']);

        // 3. The cron stand-in starts a fresh schedule:run per tick, so the
        //    every-minute sweep runs on both ticks within one minute.
        $command = 'llm-client:resume-interrupted-runs';
        $this->live->waitUntil(
            fn () => count($this->live->commandStarts($command)) >= 2,
            60,
            "two cron ticks each ran {$command}, seen in the ticks' own output"
        );
        $starts = $this->live->commandStarts($command);
        $this->assertLessThan(60, $starts[1] - $starts[0], 'both ticks fall inside one minute');

        // 4. The canary scan finds a planted canary by location, never by value.
        $this->assertSame([], $this->recorder->scanCanaries(), 'a clean run has no canary anywhere');
        $canary = $this->canaries()['model'];
        $planted = $this->live->scratchDir() . '/planted-canary.log';
        file_put_contents($planted, "boom: {$canary}\n");
        $hits = $this->recorder->scanCanaries([$planted]);
        $this->assertCount(1, $hits);
        $this->assertStringContainsString('found in', $hits[0]);
        $this->assertStringContainsString('planted-canary.log', $hits[0]);
        $this->assertStringNotContainsString($canary, $hits[0], 'the finding names the location, not the secret');
        unlink($planted);

        // 5. The live installation refuses a database it did not create (M14).
        $refused = $this->live->runOnce(['list'], ['expected_database' => 'not_the_run_created_database']);
        $this->assertSame(78, $refused->getExitCode());
        $this->assertStringContainsString(
            'live installation refused: not the run-created database',
            $refused->getErrorOutput() . $refused->getOutput()
        );

        // 6. Fast timing keeps the silence threshold below the detection
        //    window, so no process logged the boot warning.
        foreach (self::ALL as $name) {
            $this->assertStringNotContainsString(
                'progress.silence_threshold_seconds',
                $this->live->log($name),
                "{$name} did not log the silence threshold boot warning"
            );
        }

        // 7. stopAll() leaves no child process in any recorded group.
        $this->live->stopAll();
        foreach ($groups as $name => $pgid) {
            $this->assertSame([], $this->processesInGroup($pgid), "no process of {$name} survives stopAll()");
        }
    }

    private function processExists(int $pid): bool
    {
        return $pid > 0 && is_dir("/proc/{$pid}") && !$this->isZombie($pid);
    }

    private function isZombie(int $pid): bool
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");

        return $stat !== false && preg_match('/^\d+ \(.*\) (\w) /s', $stat, $m) === 1 && $m[1] === 'Z';
    }

    /** @return list<int> */
    private function processesInGroup(int $pgid): array
    {
        $found = [];
        foreach (glob('/proc/[0-9]*') ?: [] as $dir) {
            $stat = @file_get_contents("{$dir}/stat");
            if ($stat === false || !preg_match('/^(\d+) \(.*\) (\w) (-?\d+) (-?\d+) /s', $stat, $m)) {
                continue;
            }
            if ((int) $m[4] === $pgid && $m[2] !== 'Z') {
                $found[] = (int) $m[1];
            }
        }

        return $found;
    }

    private function accepts(int $port): bool
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.5);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
