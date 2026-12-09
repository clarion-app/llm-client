<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Providers\ProviderRegistry;
use ClarionApp\LlmClient\Services\OneShotFailures;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\Fixtures\OneShotStandIn\OneShotStandIn;
use Tests\TestCase;
use Throwable;

/**
 * `OneShotFailures::fromThrowable()` classifies the failures the real
 * provider clients throw, in the API order: timeout, other transport
 * failure, HTTP status, unparseable body, anything else. Every throwable
 * here comes from `ProviderRegistry::resolve($server)->chat()` against a
 * stand-in model server or a port nothing listens on; none is built by hand.
 */
class OneShotFailuresClassifierTest extends TestCase
{
    use OneShotJourney;

    public static function providerTypes(): array
    {
        return [
            'openai' => [ProviderType::OpenAI],
            'anthropic' => [ProviderType::Anthropic],
        ];
    }

    public static function statusesByType(): array
    {
        $rows = [];
        foreach ([ProviderType::OpenAI, ProviderType::Anthropic] as $type) {
            foreach ([500, 401, 429, 404, 503] as $status) {
                $rows[$type->value.' '.$status] = [$type, $status];
            }
        }

        return $rows;
    }

    /** The throwable the registered provider for S's type throws from chat(). */
    private function throwableFromChat(Server $server): Throwable
    {
        $provider = $this->app->make(ProviderRegistry::class)->resolve($server->fresh());

        try {
            $answer = $provider->chat(
                [['role' => 'user', 'content' => self::ONE_SHOT_TEXT]],
                [],
                ['model' => self::ONE_SHOT_MODEL, 'system' => self::ONE_SHOT_INSTRUCTIONS],
            );
        } catch (Throwable $e) {
            return $e;
        }

        $this->fail('the provider was expected to throw, but answered: '.json_encode($answer));
    }

    /** Classes and codes of the chain, outermost first, for failure messages only. */
    private function describeChain(Throwable $e): string
    {
        $parts = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $parts[] = get_class($current).'(code '.var_export($current->getCode(), true).')';
        }

        return implode(' <- ', $parts);
    }

    private function assertClassified(OneShotResult $result, OneShotFailureKind $kind, string $sentence, Throwable $from): void
    {
        $chain = $this->describeChain($from);
        $this->assertFalse($result->succeeded(), 'a classified failure is never a success; chain: '.$chain);
        $this->assertSame($kind, $result->failureKind, 'kind for chain: '.$chain);
        $this->assertSame($sentence, $result->reason, 'sentence for chain: '.$chain);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);
    }

    #[Test]
    #[DataProvider('providerTypes')]
    public function a_port_nothing_listens_on_is_unreachable(ProviderType $type): void
    {
        $server = $this->updateNamedServer([
            'provider_type' => $type->value,
            'server_url' => 'http://127.0.0.1:'.OneShotStandIn::freePort(),
        ]);

        $e = $this->throwableFromChat($server);

        $this->assertClassified(
            OneShotFailures::fromThrowable($e),
            OneShotFailureKind::Unreachable,
            OneShotFailures::unreachable(),
            $e,
        );
        $this->assertDecoyUntouched();
    }

    #[Test]
    #[DataProvider('providerTypes')]
    public function an_answer_slower_than_the_time_limit_is_timed_out_not_unreachable(ProviderType $type): void
    {
        config(['llm-client.providers.'.$type->value.'.timeout' => 1]);
        $server = $this->useNamedServerType($type);
        $this->namedStandIn->scenario(['answer' => 'text', 'sleep' => 3]);

        $started = microtime(true);
        $e = $this->throwableFromChat($server);
        $this->assertLessThan(2.5, microtime(true) - $started, 'the 1 s limit applied');
        $this->assertCount(1, $this->namedStandIn->requests(), 'the request reached S before the limit');

        $this->assertClassified(
            OneShotFailures::fromThrowable($e),
            OneShotFailureKind::TimedOut,
            OneShotFailures::timedOut(),
            $e,
        );
    }

    #[Test]
    #[DataProvider('statusesByType')]
    public function an_http_error_status_is_a_server_error_carrying_only_the_status(ProviderType $type, int $status): void
    {
        $server = $this->useNamedServerType($type);
        $this->namedStandIn->scenario(['answer' => 'status', 'status' => $status, 'pad' => 2000]);

        $e = $this->throwableFromChat($server);
        $this->assertCount(1, $this->namedStandIn->requests());

        $result = OneShotFailures::fromThrowable($e);

        $this->assertClassified($result, OneShotFailureKind::ServerError, OneShotFailures::serverError($status), $e);
        $this->assertStringNotContainsString(self::ONE_SHOT_TOKEN, (string) $result->reason);
        $this->assertStringNotContainsString('127.0.0.1', (string) $result->reason);
        $this->assertLessThanOrEqual(255, strlen((string) $result->reason));
    }

    #[Test]
    #[DataProvider('providerTypes')]
    public function a_body_that_is_not_json_is_an_unusable_answer(ProviderType $type): void
    {
        $server = $this->useNamedServerType($type);
        $this->namedStandIn->scenario(['answer' => 'not_json']);

        $e = $this->throwableFromChat($server);
        $this->assertCount(1, $this->namedStandIn->requests());

        $this->assertClassified(
            OneShotFailures::fromThrowable($e),
            OneShotFailureKind::UnusableAnswer,
            OneShotFailures::unusableAnswer(),
            $e,
        );
    }

    #[Test]
    public function an_anthropic_server_without_a_token_is_the_generic_failure_and_nothing_is_sent(): void
    {
        $server = $this->updateNamedServer([
            'provider_type' => ProviderType::Anthropic->value,
            'token' => null,
        ]);

        $e = $this->throwableFromChat($server);

        // The real shape of this refusal (U5): no code, no chain.
        $this->assertSame(0, $e->getCode());
        $this->assertNull($e->getPrevious());
        $this->assertSame([], $this->namedStandIn->requests(), 'nothing reached S');

        $this->assertClassified(
            OneShotFailures::fromThrowable($e),
            OneShotFailureKind::Failed,
            OneShotFailures::failed(),
            $e,
        );
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function asking_an_anthropic_server_without_a_token_fails_with_the_generic_sentence(): void
    {
        $this->updateNamedServer([
            'provider_type' => ProviderType::Anthropic->value,
            'token' => null,
        ]);

        $result = $this->oneShot()->ask($this->request());

        $this->assertFalse($result->succeeded());
        $this->assertSame(OneShotFailureKind::Failed, $result->failureKind);
        $this->assertSame('The model request could not be completed.', $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);
        $this->assertSame([], $this->namedStandIn->requests(), 'nothing reached S');
        $this->assertDecoyUntouched();
    }
}
