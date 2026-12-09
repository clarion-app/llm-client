<?php

namespace ClarionApp\LlmClient\ValueObjects;

/**
 * One single-turn request to exactly the named server and model.
 *
 * @api
 */
final class OneShotRequest
{
    public function __construct(
        public readonly string $userId,
        public readonly string $source,
        public readonly string $serverId,
        public readonly string $model,
        public readonly string $instructions,
        public readonly string $text,
    ) {}
}
