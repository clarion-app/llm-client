<?php

/**
 * The cron stand-in: every cadence it starts a fresh `schedule:run` as a new
 * process and does not wait for the previous one, as cron does. Each line the
 * ticks print is written to this process's stdout, prefixed with the unix time
 * it was seen, so a situation can see when a command started.
 */

$cadence = (float) ($argv[1] ?? 5);
$app = __DIR__ . '/live-app.php';

$ticks = [];
$next = microtime(true);

$drain = static function (array &$ticks, bool $final = false): void {
    foreach ($ticks as $i => &$tick) {
        $chunk = stream_get_contents($tick['pipe']);
        if ($chunk !== false && $chunk !== '') {
            $tick['buffer'] .= $chunk;
            while (($pos = strpos($tick['buffer'], "\n")) !== false) {
                $line = rtrim(substr($tick['buffer'], 0, $pos));
                $tick['buffer'] = substr($tick['buffer'], $pos + 1);
                if ($line !== '') {
                    fwrite(STDOUT, sprintf("%.3f tick%d %s\n", microtime(true), $tick['n'], $line));
                }
            }
        }
        $status = proc_get_status($tick['proc']);
        if (!$status['running']) {
            $rest = stream_get_contents($tick['pipe']);
            foreach (explode("\n", $tick['buffer'] . (string) $rest) as $line) {
                if (trim($line) !== '') {
                    fwrite(STDOUT, sprintf("%.3f tick%d %s\n", microtime(true), $tick['n'], rtrim($line)));
                }
            }
            fclose($tick['pipe']);
            proc_close($tick['proc']);
            unset($ticks[$i]);
        }
    }
};

$n = 0;
while (true) {
    $now = microtime(true);
    if ($now >= $next) {
        $n++;
        $proc = proc_open(
            [PHP_BINARY, $app, 'schedule:run'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        if (is_resource($proc)) {
            stream_set_blocking($pipes[1], false);
            $ticks[] = ['proc' => $proc, 'pipe' => $pipes[1], 'buffer' => '', 'n' => $n];
            fwrite(STDOUT, sprintf("%.3f tick%d started\n", microtime(true), $n));
        }
        $next += $cadence;
        if ($next < $now) {
            $next = $now + $cadence;
        }
    }
    $drain($ticks);
    usleep(100_000);
}
