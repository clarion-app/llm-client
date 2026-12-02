<?php

namespace Tests\RealProcess\Support;

use ClarionApp\TelegramIntegration\Services\TelegramApiFactory;
use ClarionApp\TelegramIntegration\Services\TelegramApiService;
use GuzzleHttp\Client;

/**
 * Builds the package's Bot API client against the Telegram stand-in, through
 * the constructor seam that already exists: no package source changes.
 */
class LiveTelegramApiFactory extends TelegramApiFactory
{
    public function __construct(private readonly string $standInUrl)
    {
    }

    public function make(string $botToken, ?int $timeout = null): TelegramApiService
    {
        return new TelegramApiService($botToken, new Client([
            'base_uri' => rtrim($this->standInUrl, '/') . "/bot{$botToken}/",
            'timeout' => $timeout ?? 35,
        ]));
    }
}
