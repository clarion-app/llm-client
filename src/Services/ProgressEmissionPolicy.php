<?php

namespace ClarionApp\LlmClient\Services;

use Carbon\CarbonInterface;
use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities;
use ClarionApp\LlmClient\ValueObjects\ProgressDecision;

/**
 * The one decision of progress emission, and it is pure: given a task's
 * status-message row, its progress, the clock, whether a refresh was asked
 * for and what the channel can do, say what to do now. It reads no
 * database and calls no channel.
 *
 * Rows of the decision are tried in order and the first match wins.
 */
class ProgressEmissionPolicy
{
    public function __construct(private readonly TaskProgressText $text)
    {
    }

    /**
     * Terminal for emission: the task is final for progress even while its
     * run has not closed yet (a stopped task reads `cancelled` as soon as the
     * stop is recorded).
     *
     * @param  array<string, mixed>  $progress
     */
    public static function isTerminal(array $progress): bool
    {
        return in_array($progress['state'] ?? null, ['finished', 'failed', 'cancelled'], true);
    }

    /**
     * Quiescent: nothing changes with time but the elapsed time, so the
     * message is updated only when what it says changes.
     *
     * @param  array<string, mixed>  $progress
     */
    public static function isQuiescent(array $progress): bool
    {
        return in_array($progress['state'] ?? null, ['waiting_on_user', 'interrupted'], true);
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    public function decide(
        AgentRunStatusMessage $row,
        array $progress,
        CarbonInterface $now,
        bool $forced,
        ChannelProgressCapabilities $capabilities,
    ): ProgressDecision {
        // The closing update was made: the row is never emitted again.
        if ($row->finalized_at !== null) {
            return ProgressDecision::none();
        }

        $append = $row->mode === AgentRunStatusMessage::MODE_APPEND;
        $hasMessage = $this->hasMessage($row, $capabilities);

        if (self::isTerminal($progress)) {
            // Only a channel that can edit has a status message to close. On
            // one that cannot, the reply (or notice) that follows is the
            // closing word.
            if ($hasMessage && $capabilities->canEdit && $row->message_ref !== null) {
                return ProgressDecision::finalizeEdit($this->fit($this->text->finalSummary($progress), $capabilities));
            }

            return ProgressDecision::finalizeSilent();
        }

        if (!$hasMessage) {
            // While the task waits on the user the question is the visible
            // thing: no first status message.
            if (($progress['state'] ?? null) === 'waiting_on_user') {
                return ProgressDecision::none();
            }

            return ProgressDecision::send($this->fit($this->text->summary($progress), $capabilities));
        }

        $show = fn () => $this->show($append, $progress, $capabilities);

        if (($progress['state'] ?? null) !== $row->last_state) {
            return $show();
        }

        if ($forced) {
            return $show();
        }

        $signatureChanged = $this->signature($progress) !== $row->last_signature;

        if (self::isQuiescent($progress)) {
            return $signatureChanged ? $show() : ProgressDecision::none();
        }

        $sinceLast = $this->secondsSince($row->last_emitted_at, $now);

        if (!$append) {
            $due = $sinceLast === null || $sinceLast >= (int) config('llm-client.progress.edit_interval_seconds', 60);

            return $due ? $show() : ProgressDecision::none();
        }

        $due = $sinceLast === null || $sinceLast >= (int) config('llm-client.progress.append_interval_seconds', 900);

        return $due && $signatureChanged ? $show() : ProgressDecision::none();
    }

    /**
     * The facts of a summary a reader would notice a change in: state, what
     * it waits on, the activity, the steps done, the structure counts, and
     * whether it has gone silent. Never a time, so a summary that only grew
     * older has the same signature.
     *
     * @param  array<string, mixed>  $progress
     */
    public function signature(array $progress): string
    {
        $activity = is_array($progress['activity'] ?? null) ? $progress['activity'] : [];
        $structure = is_array($progress['structure'] ?? null) ? $progress['structure'] : null;

        return hash('sha256', json_encode([
            $progress['state'] ?? null,
            $progress['waiting_on'] ?? null,
            $activity['kind'] ?? null,
            $activity['label'] ?? null,
            $progress['steps_completed'] ?? null,
            $structure === null ? null : [$structure['kind'] ?? null, $structure['completed'] ?? null, $structure['total'] ?? null],
            ($activity['silent_since'] ?? null) !== null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Whether a status message is on the channel. A channel that cannot edit
     * gives no reference to keep, so for it a message was sent when the row
     * counts one.
     */
    private function hasMessage(AgentRunStatusMessage $row, ChannelProgressCapabilities $capabilities): bool
    {
        if ($row->message_ref !== null && $row->message_ref !== '') {
            return true;
        }

        return !$capabilities->canEdit && (int) $row->messages_sent > 0;
    }

    /** @param  array<string, mixed>  $progress */
    private function show(bool $append, array $progress, ChannelProgressCapabilities $capabilities): ProgressDecision
    {
        $text = $this->fit($this->text->summary($progress), $capabilities);

        return $append ? ProgressDecision::send($text) : ProgressDecision::edit($text);
    }

    private function fit(string $text, ChannelProgressCapabilities $capabilities): string
    {
        $max = $capabilities->maxChars;

        return $max !== null && $max > 0 && mb_strlen($text) > $max ? mb_substr($text, 0, $max) : $text;
    }

    private function secondsSince(?CarbonInterface $at, CarbonInterface $now): ?float
    {
        if ($at === null) {
            return null;
        }

        return (float) $now->format('U.u') - (float) $at->format('U.u');
    }
}
