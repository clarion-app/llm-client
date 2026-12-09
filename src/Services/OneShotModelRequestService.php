<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Exceptions\BudgetExceededException;
use ClarionApp\LlmClient\Exceptions\OneShotRequestFailed;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Providers\ProviderRegistry;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OneShotModelRequestService implements OneShotModelRequests
{
    /** The Context keys a one-shot request must neither read nor disturb. */
    private const AMBIENT_KEYS = ['run_id', 'task_budget_id'];

    public function ask(OneShotRequest $request): OneShotResult
    {
        // Everything refused here is refused before any run, record or
        // reservation exists, so a refusal leaves nothing behind.
        $refusal = $this->refusal($request);
        if ($refusal !== null) {
            return $this->fail($request, $refusal[0], $refusal[1]);
        }

        $server = Server::find($request->serverId);
        if ($server === null) {
            return $this->fail($request, OneShotFailureKind::UnknownServer, OneShotFailures::unknownServer());
        }

        $ambient = $this->hideAmbientContext();

        try {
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
                    try {
                        $response = app(ProviderRegistry::class)
                            ->resolve($server)
                            ->chat($formatted['messages'], [], $options);
                    } catch (Throwable $e) {
                        // The run is closed with the fixed sentence, never
                        // with the provider's message, which can carry the
                        // server's address, its key or the body it sent back.
                        $classified = OneShotFailures::fromThrowable($e);

                        throw new OneShotRequestFailed(
                            $classified->failureKind,
                            $classified->reason,
                            RetryEligibility::providerStatus($e),
                            $e::class,
                        );
                    }

                    $content = $response['choices'][0]['message']['content'] ?? null;
                    if (!is_string($content) || trim($content) === '') {
                        throw new OneShotRequestFailed(OneShotFailureKind::UnusableAnswer, OneShotFailures::unusableAnswer());
                    }

                    $usageRecordId = app(MetricsRecorder::class)->recordSourceUsage(
                        $request->userId,
                        $request->source,
                        $server,
                        $request->model,
                        Context::get('run_id'),
                        is_array($response['usage'] ?? null) ? $response['usage'] : [],
                        $sent,
                        $content,
                    );

                    if ($usageRecordId === null) {
                        throw new OneShotRequestFailed(OneShotFailureKind::Failed, OneShotFailures::failed());
                    }

                    return [trim($content), $usageRecordId];
                },
            );

            return OneShotResult::answered($text, $usageRecordId);
        } catch (BudgetExceededException $e) {
            // The ceiling's refusal note is the stopped run the admission
            // already wrote; nothing of this request's own is added.
            return $this->fail($request, OneShotFailureKind::SpendingLimit, OneShotFailures::spendingLimit(), null, $e::class);
        } catch (OneShotRequestFailed $e) {
            return $this->fail($request, $e->kind, $e->getMessage(), $e->status, $e->exceptionClass);
        } catch (Throwable $e) {
            return $this->fail($request, OneShotFailureKind::Failed, OneShotFailures::failed(), null, $e::class);
        } finally {
            $this->restoreAmbientContext($ambient);
        }
    }

    /**
     * The first input rule the request breaks, in the published order, or
     * null when every rule holds and the named user exists.
     *
     * @return array{0: OneShotFailureKind, 1: string}|null
     */
    private function refusal(OneShotRequest $request): ?array
    {
        $invalid = OneShotFailureKind::InvalidRequest;

        return match (true) {
            $request->userId === '' => [$invalid, OneShotFailures::noUser()],
            preg_match('/^[a-z0-9-]{1,64}\z/', $request->source) !== 1 => [$invalid, OneShotFailures::invalidSource()],
            $request->serverId === '' => [$invalid, OneShotFailures::noServer()],
            trim($request->model) === '' => [$invalid, OneShotFailures::noModel()],
            trim($request->text) === '' => [$invalid, OneShotFailures::emptyText()],
            User::find($request->userId) === null => [$invalid, OneShotFailures::userNotFound()],
            default => null,
        };
    }

    /** One warning per failure: the kind and identifiers only, never a message. */
    private function fail(
        OneShotRequest $request,
        OneShotFailureKind $kind,
        string $sentence,
        ?int $status = null,
        ?string $exceptionClass = null,
    ): OneShotResult {
        Log::warning('One-shot model request failed', [
            'kind' => $kind->value,
            'status' => $status,
            'server_id' => $request->serverId,
            'source' => mb_substr($request->source, 0, 64),
            'exception' => $exceptionClass,
        ]);

        return OneShotResult::failed($kind, $sentence);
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
