<?php

namespace Tests\Unit\OneShot;

use ClarionApp\LlmClient\Services\OneShotFailures;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The public value types of one-shot model requests, and the fixed
 * sentences a failed request carries.
 *
 * The failure kind values and the sentences are part of the package's
 * public API: other packages store and show them, so they must not drift.
 */
class OneShotValueObjectsTest extends TestCase
{
    #[Test]
    public function failure_kinds_have_exactly_the_public_values(): void
    {
        $values = array_map(fn (OneShotFailureKind $k) => $k->value, OneShotFailureKind::cases());

        $this->assertSame([
            'invalid_request',
            'unknown_server',
            'spending_limit',
            'unreachable',
            'timed_out',
            'server_error',
            'unusable_answer',
            'failed',
        ], $values);

        $this->assertSame(OneShotFailureKind::InvalidRequest, OneShotFailureKind::from('invalid_request'));
        $this->assertSame(OneShotFailureKind::UnknownServer, OneShotFailureKind::from('unknown_server'));
        $this->assertSame(OneShotFailureKind::SpendingLimit, OneShotFailureKind::from('spending_limit'));
        $this->assertSame(OneShotFailureKind::Unreachable, OneShotFailureKind::from('unreachable'));
        $this->assertSame(OneShotFailureKind::TimedOut, OneShotFailureKind::from('timed_out'));
        $this->assertSame(OneShotFailureKind::ServerError, OneShotFailureKind::from('server_error'));
        $this->assertSame(OneShotFailureKind::UnusableAnswer, OneShotFailureKind::from('unusable_answer'));
        $this->assertSame(OneShotFailureKind::Failed, OneShotFailureKind::from('failed'));
    }

    #[Test]
    public function an_answered_result_succeeded_and_carries_the_text_and_usage_record(): void
    {
        $result = OneShotResult::answered('x', 'id');

        $this->assertTrue($result->succeeded());
        $this->assertSame('x', $result->text);
        $this->assertSame('id', $result->usageRecordId);
        $this->assertNull($result->failureKind);
        $this->assertNull($result->reason);
    }

    #[Test]
    public function a_failed_result_did_not_succeed_and_carries_the_kind_and_reason_only(): void
    {
        $reason = 'The model server could not be reached.';
        $result = OneShotResult::failed(OneShotFailureKind::Unreachable, $reason);

        $this->assertFalse($result->succeeded());
        $this->assertSame(OneShotFailureKind::Unreachable, $result->failureKind);
        $this->assertSame($reason, $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);
    }

    #[Test]
    public function every_failure_kind_builds_a_failed_result_with_that_kind(): void
    {
        foreach (OneShotFailureKind::cases() as $kind) {
            $result = OneShotResult::failed($kind, 'A reason.');

            $this->assertFalse($result->succeeded(), $kind->value);
            $this->assertSame($kind, $result->failureKind, $kind->value);
            $this->assertSame('A reason.', $result->reason, $kind->value);
        }
    }

    /**
     * @return array<string, array{0: callable(): string, 1: string}>
     */
    public static function sentences(): array
    {
        return [
            'no user' => [fn () => OneShotFailures::noUser(), 'No user was named for the request.'],
            'invalid source' => [fn () => OneShotFailures::invalidSource(), 'The source name must be 1 to 64 lowercase letters, digits or hyphens.'],
            'no server' => [fn () => OneShotFailures::noServer(), 'No model server was named for the request.'],
            'no model' => [fn () => OneShotFailures::noModel(), 'No model was named for the request.'],
            'empty text' => [fn () => OneShotFailures::emptyText(), 'The request text is empty.'],
            'user not found' => [fn () => OneShotFailures::userNotFound(), 'The named user does not exist.'],
            'unknown server' => [fn () => OneShotFailures::unknownServer(), 'The named model server does not exist.'],
            'spending limit' => [fn () => OneShotFailures::spendingLimit(), 'A spending limit has been reached, so the request was not sent.'],
            'unreachable' => [fn () => OneShotFailures::unreachable(), 'The model server could not be reached.'],
            'timed out' => [fn () => OneShotFailures::timedOut(), 'The model server did not answer in time.'],
            'server error 100' => [fn () => OneShotFailures::serverError(100), 'The model server refused or failed the request (HTTP 100).'],
            'server error 401' => [fn () => OneShotFailures::serverError(401), 'The model server refused or failed the request (HTTP 401).'],
            'server error 500' => [fn () => OneShotFailures::serverError(500), 'The model server refused or failed the request (HTTP 500).'],
            'server error 599' => [fn () => OneShotFailures::serverError(599), 'The model server refused or failed the request (HTTP 599).'],
            'unusable answer' => [fn () => OneShotFailures::unusableAnswer(), "The model server's answer could not be used."],
            'failed' => [fn () => OneShotFailures::failed(), 'The model request could not be completed.'],
        ];
    }

    #[Test]
    #[DataProvider('sentences')]
    public function each_failure_sentence_is_the_published_text_and_fits_a_reason_column(callable $sentence, string $expected): void
    {
        $actual = $sentence();

        $this->assertSame($expected, $actual);
        $this->assertLessThanOrEqual(255, mb_strlen($actual));
    }

    #[Test]
    public function the_input_sentences_are_all_different(): void
    {
        $sentences = [
            OneShotFailures::noUser(),
            OneShotFailures::invalidSource(),
            OneShotFailures::noServer(),
            OneShotFailures::noModel(),
            OneShotFailures::emptyText(),
            OneShotFailures::userNotFound(),
        ];

        $this->assertCount(6, array_unique($sentences));
    }
}
