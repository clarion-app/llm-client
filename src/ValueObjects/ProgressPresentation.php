<?php

namespace ClarionApp\LlmClient\ValueObjects;

/**
 * One status message to show: its plain, already capped text, the task it
 * belongs to (for the control), whether the refresh control goes with it,
 * whether it is the closing update, and the task state it describes.
 */
final readonly class ProgressPresentation
{
    public function __construct(
        public string $text,
        public string $runId,
        public bool $withControl,
        public bool $final,
        public string $state,
    ) {
    }
}
