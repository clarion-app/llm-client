<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;

final class OneShotModelRequestService implements OneShotModelRequests
{
    public function ask(OneShotRequest $request): OneShotResult
    {
        return OneShotResult::failed(OneShotFailureKind::Failed, '');
    }
}
