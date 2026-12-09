<?php

namespace ClarionApp\LlmClient\Contracts;

use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;

/**
 * @api
 */
interface OneShotModelRequests
{
    /**
     * Send one single-turn request to exactly the named server and model,
     * with no tools, no history, no streaming and no retry. Never throws.
     */
    public function ask(OneShotRequest $request): OneShotResult;
}
