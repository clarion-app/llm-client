<?php

namespace ClarionApp\LlmClient\ValueObjects;

/**
 * Why a one-shot model request failed.
 *
 * @api
 */
enum OneShotFailureKind: string
{
    case InvalidRequest = 'invalid_request';
    case UnknownServer  = 'unknown_server';
    case SpendingLimit  = 'spending_limit';
    case Unreachable    = 'unreachable';
    case TimedOut       = 'timed_out';
    case ServerError    = 'server_error';
    case UnusableAnswer = 'unusable_answer';
    case Failed         = 'failed';
}
