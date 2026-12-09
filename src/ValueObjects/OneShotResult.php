<?php

namespace ClarionApp\LlmClient\ValueObjects;

/**
 * The outcome of a one-shot model request.
 *
 * @api
 */
final class OneShotResult
{
    private function __construct(
        public readonly ?string $text,
        public readonly ?OneShotFailureKind $failureKind,
        public readonly ?string $reason,
        public readonly ?string $usageRecordId,
    ) {}

    public static function answered(string $text, ?string $usageRecordId): self
    {
        return new self($text, null, null, $usageRecordId);
    }

    public static function failed(OneShotFailureKind $kind, string $reason): self
    {
        return new self(null, $kind, $reason, null);
    }

    public function succeeded(): bool
    {
        return $this->failureKind === null;
    }
}
