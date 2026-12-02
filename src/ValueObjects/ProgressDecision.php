<?php

namespace ClarionApp\LlmClient\ValueObjects;

/**
 * What the emission policy decided to do now: nothing, send a new message,
 * edit the current one, or close the row out (with a last edit, or without
 * any word to the channel). There is no replacement kind: a replacement is
 * how the emitter carries out an edit the channel refused.
 */
final readonly class ProgressDecision
{
    public const NONE = 'none';
    public const SEND = 'send';
    public const EDIT = 'edit';
    public const FINALIZE_EDIT = 'finalize_edit';
    public const FINALIZE_SILENT = 'finalize_silent';

    private function __construct(
        public string $kind,
        public ?string $text = null,
        public bool $final = false,
    ) {
    }

    public static function none(): self
    {
        return new self(self::NONE);
    }

    public static function send(string $text): self
    {
        return new self(self::SEND, $text);
    }

    public static function edit(string $text): self
    {
        return new self(self::EDIT, $text);
    }

    public static function finalizeEdit(string $text): self
    {
        return new self(self::FINALIZE_EDIT, $text, true);
    }

    public static function finalizeSilent(): self
    {
        return new self(self::FINALIZE_SILENT, null, true);
    }
}
