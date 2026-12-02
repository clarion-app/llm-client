<?php

namespace ClarionApp\LlmClient\ValueObjects;

/**
 * What a channel adapter reports after trying to send or edit a status
 * message. Adapters return failures rather than throwing.
 */
final readonly class ProgressDelivery
{
    public const SENT = 'sent';
    public const EDITED = 'edited';
    public const UNCHANGED = 'unchanged';
    public const NOT_EDITABLE = 'not_editable';
    public const FAILED = 'failed';

    private function __construct(
        public string $kind,
        public ?string $messageRef = null,
        public ?string $failureReason = null,
    ) {
    }

    /**
     * A new status message was sent; `$messageRef` names it for later edits
     * (null for a channel that gives no reference, which is never edited).
     */
    public static function sent(?string $messageRef = null): self
    {
        return new self(self::SENT, $messageRef);
    }

    public static function edited(): self
    {
        return new self(self::EDITED);
    }

    /** The message already read exactly this: nothing to change. */
    public static function unchanged(): self
    {
        return new self(self::UNCHANGED);
    }

    /** The message cannot be edited any more (gone, too old, not the bot's). */
    public static function notEditable(string $reason): self
    {
        return new self(self::NOT_EDITABLE, null, $reason);
    }

    public static function failed(string $reason): self
    {
        return new self(self::FAILED, null, $reason);
    }
}
