<?php

namespace ClarionApp\LlmClient\Contracts;

/**
 * What a messaging channel may ask of a task's progress on the user's behalf.
 */
interface ProgressStatusRequests
{
    /**
     * Refresh the run's status message now, for its owner. Returns the
     * acknowledgement text. Never throws.
     */
    public function refresh(string $userId, string $runId): string;
}
