<?php

namespace Tests\RealProcess\Support;

use Laravel\Passport\PersonalAccessTokenFactory;
use Laravel\Passport\PersonalAccessTokenResult;
use Laravel\Passport\Token;

/**
 * Stands in for Passport's personal access tokens, which need an OAuth
 * authorization server. A token carries its user id and a signature made with
 * the installation's app key, so any live process can verify one.
 */
class LiveTokenFactory extends PersonalAccessTokenFactory
{
    public function __construct(private readonly string $appKey)
    {
    }

    public function make(string|int $userId, string $name, array $scopes, string $provider): PersonalAccessTokenResult
    {
        return new class([
            'access_token' => self::mint((string) $userId, $this->appKey),
            'access_token_id' => 'live-' . bin2hex(random_bytes(4)),
        ]) extends PersonalAccessTokenResult {
            /** Callers revoke the token when they are done; there is no row to revoke. */
            public function getToken(): ?Token
            {
                return new class extends Token {
                    public function revoke(): bool
                    {
                        return true;
                    }
                };
            }
        };
    }

    public static function mint(string $userId, string $appKey): string
    {
        return 'live.' . $userId . '.' . hash_hmac('sha256', $userId, $appKey);
    }

    public static function userFor(string $token, string $appKey): ?string
    {
        if (!preg_match('/^live\.([0-9a-f-]+)\.([0-9a-f]{64})$/', $token, $m)) {
            return null;
        }

        return hash_equals(hash_hmac('sha256', $m[1], $appKey), $m[2]) ? $m[1] : null;
    }
}
