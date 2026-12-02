<?php

namespace ClarionApp\LlmClient\ValueObjects;

/**
 * What a channel can do with a status message: whether it can edit one in
 * place, whether it can attach a control to it, and the longest text it
 * takes in one message (null: no limit).
 */
final readonly class ChannelProgressCapabilities
{
    public function __construct(
        public bool $canEdit,
        public bool $supportsControls,
        public ?int $maxChars = null,
    ) {
    }

    /** A channel that can neither edit nor attach a control. */
    public static function none(): self
    {
        return new self(false, false, null);
    }
}
