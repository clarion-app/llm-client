<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Exceptions\OneShotRequestFailed;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Providers\ProviderRegistry;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use Illuminate\Support\Facades\Context;
use Throwable;

final class OneShotModelRequestService implements OneShotModelRequests
{
    /** The Context keys a one-shot request must neither read nor disturb. */
    private const AMBIENT_KEYS = ['run_id', 'task_budget_id'];

    public function ask(OneShotRequest $request): OneShotResult
    {
        $ambient = $this->hideAmbientContext();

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

            $sent = $request->instructions === ''
                ? $request->text
                : $request->instructions."\n".$request->text;

            [$text, $usageRecordId] = app(RunTraceRecorder::class)->traceSystemRun(
                $request->source,
                $request->userId,
                null,
                function () use ($request, $server, $formatted, $options, $sent): array {
                    $response = app(ProviderRegistry::class)
                        ->resolve($server)
                        ->chat($formatted['messages'], [], $options);

                    $content = $response['choices'][0]['message']['content'] ?? null;
                    $answer = is_string($content) ? $content : '';

                    $usageRecordId = app(MetricsRecorder::class)->recordSourceUsage(
                        $request->userId,
                        $request->source,
                        $server,
                        $request->model,
                        Context::get('run_id'),
                        is_array($response['usage'] ?? null) ? $response['usage'] : [],
                        $sent,
                        $answer,
                    );

                    if ($usageRecordId === null) {
                        throw new OneShotRequestFailed(OneShotFailureKind::Failed, OneShotFailures::failed());
                    }

                    return [trim($answer), $usageRecordId];
                },
            );

            return OneShotResult::answered($text, $usageRecordId);
        } catch (OneShotRequestFailed $e) {
            return OneShotResult::failed($e->kind, $e->getMessage());
        } catch (Throwable) {
            return OneShotResult::failed(OneShotFailureKind::Failed, OneShotFailures::failed());
        } finally {
            $this->restoreAmbientContext($ambient);
        }
    }

    /**
     * Take the run and task left in Context by whatever is calling, so that
     * nothing this request writes is attributed to them.
     *
     * @return array<string, mixed> the keys that were present, with their values
     */
    private function hideAmbientContext(): array
    {
        $saved = [];

        foreach (self::AMBIENT_KEYS as $key) {
            if (Context::has($key)) {
                $saved[$key] = Context::get($key);
            }
            Context::forget($key);
        }

        return $saved;
    }

    /** Put Context back exactly as it was before the request. */
    private function restoreAmbientContext(array $saved): void
    {
        foreach (self::AMBIENT_KEYS as $key) {
            if (array_key_exists($key, $saved)) {
                Context::add($key, $saved[$key]);
            } else {
                Context::forget($key);
            }
        }
    }
}
