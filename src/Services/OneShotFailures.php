<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use Throwable;

/**
 * Fixed failure sentences for one-shot model requests, and the
 * classification of a thrown provider failure into a failure kind.
 */
final class OneShotFailures
{
    public static function noUser(): string
    {
        return 'No user was named for the request.';
    }

    public static function invalidSource(): string
    {
        return 'The source name must be 1 to 64 lowercase letters, digits or hyphens.';
    }

    public static function noServer(): string
    {
        return 'No model server was named for the request.';
    }

    public static function noModel(): string
    {
        return 'No model was named for the request.';
    }

    public static function emptyText(): string
    {
        return 'The request text is empty.';
    }

    public static function userNotFound(): string
    {
        return 'The named user does not exist.';
    }

    public static function unknownServer(): string
    {
        return 'The named model server does not exist.';
    }

    public static function spendingLimit(): string
    {
        return 'A spending limit has been reached, so the request was not sent.';
    }

    public static function unreachable(): string
    {
        return 'The model server could not be reached.';
    }

    public static function timedOut(): string
    {
        return 'The model server did not answer in time.';
    }

    public static function serverError(int $status): string
    {
        return 'The model server refused or failed the request (HTTP '.$status.').';
    }

    public static function unusableAnswer(): string
    {
        return "The model server's answer could not be used.";
    }

    public static function failed(): string
    {
        return 'The model request could not be completed.';
    }

    public static function fromThrowable(Throwable $e): OneShotResult
    {
        return OneShotResult::failed(OneShotFailureKind::Failed, '');
    }
}
