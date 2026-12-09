<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Providers\ProviderRegistry;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use Throwable;

final class OneShotModelRequestService implements OneShotModelRequests
{
    public function ask(OneShotRequest $request): OneShotResult
    {
        try {
            $server = Server::find($request->serverId);

            $messages = [];
            if ($request->instructions !== '') {
                $messages[] = ['role' => 'system', 'content' => $request->instructions];
            }
            $messages[] = ['role' => 'user', 'content' => $request->text];

            $formatted = app(MessageFormatter::class)->formatForProvider($messages, $server->provider_type);

            $options = ['model' => $request->model];
            if ($formatted['system'] !== '') {
                $options['system'] = $formatted['system'];
            }

            $text = app(RunTraceRecorder::class)->traceSystemRun(
                $request->source,
                $request->userId,
                null,
                function () use ($server, $formatted, $options): string {
                    $response = app(ProviderRegistry::class)
                        ->resolve($server)
                        ->chat($formatted['messages'], [], $options);

                    $content = $response['choices'][0]['message']['content'] ?? null;

                    return trim(is_string($content) ? $content : '');
                },
            );

            return OneShotResult::answered($text, null);
        } catch (Throwable) {
            return OneShotResult::failed(OneShotFailureKind::Failed, OneShotFailures::failed());
        }
    }
}
