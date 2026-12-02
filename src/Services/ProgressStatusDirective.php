<?php

namespace ClarionApp\LlmClient\Services;

/**
 * Whether a message is an on-demand status request: its first line, trimmed,
 * is "/status" or "/status@<name>" in any case and nothing else is on that
 * line. Free text such as "how is it going?" is never interpreted.
 */
class ProgressStatusDirective
{
    public static function matches(string $message): bool
    {
        $firstLine = preg_split('/\R/u', $message, 2)[0] ?? '';

        return preg_match('/^\s*\/status(@[A-Za-z0-9_]+)?\s*$/iu', $firstLine) === 1;
    }
}
