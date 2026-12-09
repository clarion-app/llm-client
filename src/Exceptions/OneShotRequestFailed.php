<?php

namespace ClarionApp\LlmClient\Exceptions;

use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;

/**
 * Raised inside a one-shot request's traced work to end it as a failure.
 * Its message is the fixed sentence for the kind, so the run is closed
 * `failed` with that sentence and never with a server's or engine's text.
 *
 * @internal
 */
final class OneShotRequestFailed extends \RuntimeException
{
    public function __construct(
        public readonly OneShotFailureKind $kind,
        string $sentence,
        public readonly ?int $status = null,
        public readonly ?string $exceptionClass = null,
    ) {
        parent::__construct($sentence);
    }
}
