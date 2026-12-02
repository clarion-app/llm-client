<?php

namespace ClarionApp\LlmClient\Support;

/**
 * Makes a failure reason fit to store, log, show to a model or hand to a
 * user: any bot token an adapter's error carried (in an API URL or on its
 * own) is removed, and the text is cut to the reason column's length.
 */
final class RecordableReason
{
    public const MAX_CHARS = 512;

    public static function of(string $reason): string
    {
        $reason = (string) preg_replace('~/bot\d+:[A-Za-z0-9_-]+~', '/bot[bot token]', $reason);
        $reason = (string) preg_replace('~\b\d{5,}:[A-Za-z0-9_-]{20,}~', '[bot token]', $reason);

        if (mb_strlen($reason) > self::MAX_CHARS) {
            $reason = mb_substr($reason, 0, self::MAX_CHARS - 1).'…';
        }

        return $reason;
    }
}
