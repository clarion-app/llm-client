<?php

namespace Tests\RealProcess\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * The machine record of a run (tests/RealProcess/outcomes/<utc>-<sha>.json)
 * and the canary scan.
 *
 * A canary is a secret-looking value planted in the installation's
 * configuration (the model server's token, the bot token). It must never reach
 * a log, an outcome file or a user-visible column. A hit is reported by its
 * kind and its location, never by the value.
 */
final class OutcomeRecorder
{
    public const COULD_NOT_BE_EXERCISED = 'could_not_be_exercised';

    /** Text columns a canary must not reach, besides every text column of agent_questions. */
    private const TEXT_COLUMNS = [
        'messages' => ['content'],
        'agent_runs' => ['end_reason'],
        'agent_run_steps' => ['end_reason'],
        'agent_run_actions' => ['content', 'failure_reason'],
        'consensus_requests' => ['failure_reason'],
        'agent_run_status_messages' => ['last_failure_reason'],
    ];

    /** @var array<string, array<string, mixed>> */
    private static array $run = [];
    /** @var list<array<string, mixed>> */
    private static array $situations = [];
    private static ?string $file = null;
    private static bool $tableRegistered = false;

    /** @var array<string, string> extra log name => path (the stand-ins' own logs) */
    private array $extraLogs = [];
    /** @var array<string, mixed> */
    private array $observations = [];

    /** @param array<string, string> $canaries kind => value */
    public function __construct(
        private readonly LiveInstallation $live,
        private readonly array $canaries,
        private readonly string $timing,
        private readonly string $outcomeDir,
    ) {
    }

    public function addLog(string $name, string $path): void
    {
        $this->extraLogs[$name] = $path;
    }

    public function observe(string $key, mixed $value): void
    {
        $this->observations[$key] = $value;
    }

    /** @return array<string, mixed> */
    public function observations(): array
    {
        return $this->observations;
    }

    // ------------------------------------------------------------------
    // Canary scan
    // ------------------------------------------------------------------

    /**
     * @param list<string>|null $extraFiles more files to scan, besides the standard places
     * @return list<string> findings, "<kind> canary found in <location>"
     */
    public function scanCanaries(?array $extraFiles = null): array
    {
        $findings = [];

        foreach ($this->live->logPaths() as $name => $path) {
            $findings = array_merge($findings, $this->scanFile($path, "process log {$name}"));
        }
        foreach ($this->extraLogs as $name => $path) {
            $findings = array_merge($findings, $this->scanFile($path, "stand-in log {$name}"));
        }
        if (self::$file !== null && is_file(self::$file)) {
            $findings = array_merge($findings, $this->scanFile(self::$file, 'outcome file'));
        }
        foreach ($extraFiles ?? [] as $path) {
            $findings = array_merge($findings, $this->scanFile($path, 'file ' . basename($path)));
        }

        return array_merge($findings, $this->scanDatabase());
    }

    /** @return list<string> findings for logs that report a clamped measurement */
    public function scanClamped(): array
    {
        $findings = [];
        foreach ($this->live->logPaths() as $name => $path) {
            $content = is_file($path) ? (string) file_get_contents($path) : '';
            foreach (['product_ms clamped', 'duration clamped'] as $needle) {
                if (str_contains($content, $needle)) {
                    $findings[] = "'{$needle}' found in process log {$name}";
                }
            }
        }

        return $findings;
    }

    /** @return list<string> */
    private function scanFile(string $path, string $location): array
    {
        if (!is_file($path)) {
            return [];
        }
        $content = (string) file_get_contents($path);
        $findings = [];
        foreach ($this->needles() as $kind => $needles) {
            foreach ($needles as $needle) {
                if ($needle !== '' && str_contains($content, $needle)) {
                    $findings[] = "{$kind} canary found in {$location}";
                    break;
                }
            }
        }

        return $findings;
    }

    /** @return list<string> */
    private function scanDatabase(): array
    {
        $findings = [];

        try {
            $tables = self::TEXT_COLUMNS;
            if (Schema::hasTable('agent_questions')) {
                $tables['agent_questions'] = array_values(array_map(
                    fn ($column) => $column['name'],
                    array_filter(
                        Schema::getColumns('agent_questions'),
                        fn ($column) => preg_match('/char|text|json/i', (string) $column['type_name']) === 1,
                    ),
                ));
            }

            foreach ($tables as $table => $columns) {
                if (!Schema::hasTable($table)) {
                    continue;
                }
                foreach ($columns as $column) {
                    if (!Schema::hasColumn($table, $column)) {
                        continue;
                    }
                    foreach ($this->needles() as $kind => $needles) {
                        foreach ($needles as $needle) {
                            $rows = DB::table($table)->where($column, 'like', '%' . $needle . '%')->limit(3)->get();
                            foreach ($rows as $row) {
                                $id = $row->id ?? '?';
                                $findings[] = "{$kind} canary found in {$table}.{$column} row {$id}";
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $findings[] = 'canary scan of the database could not run: ' . $this->redact(get_class($e));
        }

        return $findings;
    }

    /** @return array<string, list<string>> */
    private function needles(): array
    {
        $needles = [];
        foreach ($this->canaries as $kind => $value) {
            $needles[$kind] = array_values(array_unique(array_filter([
                $value,
                str_contains($value, ':') ? substr($value, strpos($value, ':') + 1) : '',
            ])));
        }

        return $needles;
    }

    public function redact(string $text): string
    {
        foreach ($this->needles() as $needles) {
            foreach ($needles as $needle) {
                $text = str_replace($needle, '<redacted>', $text);
            }
        }

        return $text;
    }

    // ------------------------------------------------------------------
    // The outcome file
    // ------------------------------------------------------------------

    /**
     * @param list<string>         $checks
     * @param array<string, mixed> $observations
     */
    public function record(
        string $situation,
        array $checks,
        string $outcome,
        float $startedAt,
        float $endedAt,
        ?string $message = null,
        ?string $reason = null,
        array $observations = [],
    ): void {
        $entry = [
            'situation' => $situation,
            'checks' => $checks,
            'outcome' => $outcome,
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $startedAt),
            'ended_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $endedAt),
            'seconds' => round($endedAt - $startedAt, 1),
        ];
        if ($message !== null) {
            $entry['message'] = $this->redact($message);
        }
        if ($reason !== null) {
            $entry['reason'] = $this->redact($reason);
        }
        $entry['observations'] = (object) ($observations + $this->observations);

        self::initialiseRun();
        self::$situations[] = $entry;

        @mkdir($this->outcomeDir, 0775, true);
        self::$file ??= $this->outcomeDir . '/' . gmdate('Ymd\THis\Z', (int) self::$run['started']) . '-' . self::$run['sha'] . '.json';
        file_put_contents(self::$file, json_encode([
            'run' => [
                'started_at' => gmdate('Y-m-d\TH:i:s\Z', (int) self::$run['started']),
                'sha' => self::$run['sha'],
                'timing' => $this->timing,
                'php' => PHP_VERSION,
                'mariadb' => $this->mariadbVersion(),
            ],
            'situations' => self::$situations,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        if (!self::$tableRegistered) {
            self::$tableRegistered = true;
            register_shutdown_function([self::class, 'printSummary']);
        }
    }

    public static function currentFile(): ?string
    {
        return self::$file;
    }

    public static function printSummary(): void
    {
        if (self::$situations === []) {
            return;
        }
        $out = "\nLive verification outcomes";
        if (self::$file !== null) {
            $out .= ' (' . basename(self::$file) . ')';
        }
        $out .= "\n";
        $out .= sprintf("%-6s %-30s %-24s %8s\n", 'Id', 'Checks', 'Outcome', 'Seconds');
        foreach (self::$situations as $s) {
            $out .= sprintf("%-6s %-30s %-24s %8.1f\n", $s['situation'], substr(implode(',', $s['checks']), 0, 30), $s['outcome'], $s['seconds']);
        }
        fwrite(STDOUT, $out);
    }

    private static function initialiseRun(): void
    {
        if (self::$run !== []) {
            return;
        }
        $sha = 'nogit';
        try {
            $git = new Process(['git', 'rev-parse', '--short', 'HEAD'], dirname(__DIR__, 3));
            $git->run();
            if ($git->isSuccessful() && trim($git->getOutput()) !== '') {
                $sha = trim($git->getOutput());
            }
        } catch (\Throwable) {
        }
        self::$run = ['started' => microtime(true), 'sha' => $sha];
    }

    private function mariadbVersion(): string
    {
        try {
            return (string) (DB::selectOne('select version() as v')->v ?? 'unknown');
        } catch (\Throwable) {
            return 'unknown';
        }
    }
}
