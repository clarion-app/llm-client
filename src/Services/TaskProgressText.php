<?php

namespace ClarionApp\LlmClient\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Every progress word on every messaging channel, composed from the one
 * progress array RunProgressQuery returns. No other class composes progress
 * text. The text never carries an identifier, an argument, an end reason,
 * provider or channel error text, a status code, a link, a bot token, a
 * percentage or an estimated time.
 *
 * Every summary and reply starts with the marker "Task status", so it is
 * never mistaken for the task's own reply.
 */
class TaskProgressText
{
    private const MARKER = 'Task status';

    private const LABEL_MAX = 80;

    /** States in which nothing happens until the user (or the system) acts, so the text holds nothing relative to now. */
    private function quiescent(array $progress): bool
    {
        return in_array($progress['state'] ?? null, ['waiting_on_user', 'interrupted'], true);
    }

    private function terminal(array $progress): bool
    {
        return in_array($progress['state'] ?? null, ['finished', 'failed', 'cancelled'], true);
    }

    /** The live status message (edit mode and append mode). */
    public function summary(array $progress): string
    {
        return $this->compose($progress, true, false);
    }

    /** The closing edit: no "Now:" line, the total time. */
    public function finalSummary(array $progress): string
    {
        return $this->compose($progress, false, false);
    }

    /** The answer to an on-demand request; it is read once, so it keeps the live elapsed time. */
    public function statusReply(array $progress, int $othersRunning): string
    {
        $text = $this->compose($progress, true, true, $othersRunning);

        return $text;
    }

    /** The answer when nothing is in progress; names how and how long ago the last task ended. */
    public function nothingRunning(?array $lastEnded): string
    {
        $head = self::MARKER.' — nothing is running right now.';
        $endedAt = $lastEnded === null ? null : $this->time($lastEnded['ended_at'] ?? null);
        if ($lastEnded === null || $endedAt === null
            || $endedAt->lessThan(now()->subHours((int) config('llm-client.progress.recent_end_hours', 24)))) {
            return $head;
        }

        $how = match ($lastEnded['state'] ?? null) {
            'finished' => 'finished',
            'failed' => 'ended because of an error',
            default => 'was stopped',
        };

        return $this->cap($head."\n".'Your last task '.$how.' '.$this->ago($endedAt).'.');
    }

    public function refreshButton(): string
    {
        return 'Refresh';
    }

    public function refreshAcknowledged(): string
    {
        return 'Status refreshed.';
    }

    public function refreshNeutral(): string
    {
        return 'Nothing is running for this task any more.';
    }

    /** The acknowledgement of a refresh when the task has ended: names how, and nothing is redrawn. */
    public function refreshEnded(string $state): string
    {
        return match ($state) {
            'failed' => 'This task stopped because of an error.',
            'cancelled' => 'This task was stopped.',
            default => 'This task has finished.',
        };
    }

    public function refreshFailed(): string
    {
        return 'The status could not be refreshed just now.';
    }

    /** @param array<string, mixed> $activity */
    public function activityPhrase(array $activity): string
    {
        return match ($activity['kind'] ?? 'between_steps') {
            'waiting_for_model' => 'Thinking (waiting for the model)',
            'running_tool' => $this->label($activity['label'] ?? null) ?? 'Running an action',
            'waiting_on_helpers' => 'Waiting on helpers'.(isset($activity['label']) && is_string($activity['label']) ? ' — '.$this->label($activity['label']) : ''),
            'waiting_to_retry' => 'Waiting to try the model service again',
            default => 'Between steps',
        };
    }

    public function duration(int $ms): string
    {
        $seconds = max(0, intdiv($ms, 1000));
        if ($seconds < 60) {
            return "{$seconds} s";
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return "{$minutes} min";
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0 ? "{$hours} h" : "{$hours} h {$rest} min";
    }

    public function ago(CarbonInterface $at): string
    {
        return $this->duration(max(0, (int) $at->diffInMilliseconds(now(), false))).' ago';
    }

    public function in(CarbonInterface $at): string
    {
        $ms = (int) now()->diffInMilliseconds($at, false);

        return $ms <= 0 ? 'in a moment' : 'in '.$this->duration($ms);
    }

    // ---------------------------------------------------------------

    private function compose(array $progress, bool $withNow, bool $live, int $othersRunning = 0): string
    {
        $state = $progress['state'] ?? 'working';
        $lines = [self::MARKER.' — '.$this->headline($progress)];

        $now = $this->nowLine($progress);
        if ($withNow && $now !== null) {
            $lines[] = $now;
        }
        $extra = $this->extraLine($progress);
        if ($extra !== null) {
            $lines[] = $extra;
        }
        $lines[] = $this->doneLine($progress);
        $lines[] = $this->elapsedLine($progress, $live);
        if ($othersRunning > 0) {
            $lines[] = $othersRunning === 1
                ? '1 other task is also running.'
                : "{$othersRunning} other tasks are also running.";
        }

        return $this->cap(implode("\n", array_filter($lines, fn ($l) => $l !== null && $l !== '')));
    }

    private function headline(array $progress): string
    {
        $activity = $progress['activity'] ?? [];

        return match ($progress['state'] ?? 'working') {
            'working' => '⏳ Working'.$this->silenceSuffix($activity),
            'waiting_on_user' => match ($progress['waiting_on'] ?? null) {
                'question_stopped' => '⏹ Stopped — waiting for your answer',
                'confirmation' => '❓ Waiting for your confirmation',
                'budget_ceiling' => "❓ Waiting for your decision on this task's limits",
                default => '❓ Waiting for your answer',
            },
            'waiting_provider_retry' => '⏸ Waiting for the model service',
            'interrupted' => '⚠ Interrupted — will continue automatically',
            'resuming' => '↻ Resuming from where it left off',
            'finished' => '✔ Finished',
            'failed' => '✖ Stopped because of an error',
            'cancelled' => match ($progress['end_detail'] ?? null) {
                'user_stopped' => '⏹ Stopped by you',
                'budget_stopped' => "⏹ Stopped at this task's limits",
                default => '⏹ Stopped',
            },
            default => '⏳ Working',
        };
    }

    private function silenceSuffix(array $activity): string
    {
        $since = $this->time($activity['silent_since'] ?? null);

        return $since === null ? '' : ' — no sign of activity since '.$this->ago($since);
    }

    private function nowLine(array $progress): ?string
    {
        $state = $progress['state'] ?? 'working';
        if ($this->quiescent($progress) || $this->terminal($progress)) {
            return null;
        }

        $activity = $progress['activity'] ?? [];
        $line = 'Now: '.$this->activityPhrase($activity);
        $kind = $activity['kind'] ?? '';

        $details = [];
        $started = $this->time($activity['started_at'] ?? null);
        if ($started !== null && in_array($kind, ['running_tool', 'waiting_for_model', 'waiting_on_helpers'], true)) {
            $details[] = ($kind === 'running_tool' ? 'running for ' : 'for ').$this->duration((int) max(0, $started->diffInMilliseconds(now(), false)));
        }
        $alive = $this->time($activity['last_alive_at'] ?? null);
        if ($alive !== null && $started !== null) {
            $details[] = 'last active '.$this->ago($alive);
        }
        if ($details !== []) {
            $line .= ' ('.implode(', ', $details).')';
        }

        $silent = $this->time($activity['silent_since'] ?? null);
        if ($silent !== null && $state === 'working') {
            $line .= '. No sign of activity since '.$this->ago($silent);
        }

        return $line;
    }

    private function extraLine(array $progress): ?string
    {
        return match ($progress['state'] ?? 'working') {
            'waiting_on_user' => match ($progress['waiting_on'] ?? null) {
                'question_stopped' => 'Answer the question in this chat to continue.',
                'confirmation' => 'The request is in this chat.',
                'budget_ceiling' => 'The choice is in this chat.',
                default => 'The question is in this chat.',
            },
            'waiting_provider_retry' => ($next = $this->time($progress['next_attempt_at'] ?? null)) === null
                ? null
                : 'Next try '.$this->in($next).'.',
            default => null,
        };
    }

    private function doneLine(array $progress): string
    {
        $steps = (int) ($progress['steps_completed'] ?? 0);
        $line = 'Done so far: '.$steps.($steps === 1 ? ' step' : ' steps');
        $structure = $progress['structure'] ?? null;
        if (is_array($structure) && isset($structure['label']) && is_string($structure['label'])) {
            return $line.' · '.$this->label($structure['label']);
        }

        return $this->terminal($progress) ? $line : $line.' · remaining work not known';
    }

    private function elapsedLine(array $progress, bool $live): string
    {
        $resumed = (int) ($progress['resume_count'] ?? 0);
        $suffix = $resumed === 1 ? ' · resumed once' : ($resumed > 1 ? " · resumed {$resumed} times" : '');
        $elapsed = $this->duration((int) ($progress['elapsed_ms'] ?? 0));

        if ($this->terminal($progress)) {
            $details = ($progress['state'] ?? null) === 'failed' ? '; the details are in this chat.' : '.';

            return 'Took '.$elapsed.$suffix.$details;
        }
        if ($this->quiescent($progress) && ! $live) {
            $started = $this->time($progress['started_at'] ?? null);
            $last = $this->time($progress['last_progress_at'] ?? null);
            if ($started !== null && $last !== null) {
                $elapsed = $this->duration((int) max(0, $started->diffInMilliseconds($last, false)));
            }

            return 'Worked for '.$elapsed.' so far'.$suffix;
        }

        return 'Running for '.$elapsed.$suffix;
    }

    private function label(mixed $label): ?string
    {
        if (! is_string($label) || $label === '') {
            return null;
        }

        return mb_strlen($label) > self::LABEL_MAX ? mb_substr($label, 0, self::LABEL_MAX - 1).'…' : $label;
    }

    private function time(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }

    private function cap(string $text): string
    {
        $max = (int) config('llm-client.progress.max_summary_chars', 1000);

        return $max > 0 && mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }
}
