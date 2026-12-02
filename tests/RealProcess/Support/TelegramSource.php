<?php

namespace Tests\RealProcess\Support;

use Composer\Autoload\ClassLoader;

/**
 * Loads the Telegram provider into the live installation and into the test
 * application (so the harness's own migrate creates its tables on the
 * throwaway database), and points its Bot API client at the stand-in.
 */
final class TelegramSource
{
    public const PROVIDER = 'ClarionApp\\TelegramIntegration\\TelegramIntegrationServiceProvider';
    private const NAMESPACE = 'ClarionApp\\TelegramIntegration\\';

    public static function defaultPath(): string
    {
        $configured = getenv('LIVE_VERIFY_TELEGRAM_SRC');

        return $configured !== false && $configured !== ''
            ? $configured
            : dirname(__DIR__, 4) . '/telegram-integration/telegram-integration-backend/src';
    }

    /** The resolved source directory, or null when it does not exist. */
    public static function resolve(): ?string
    {
        $path = realpath(self::defaultPath());

        return $path !== false && is_dir($path) ? $path : null;
    }

    public static function register(string $src): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->addPsr4(self::NAMESPACE, $src);

            return;
        }
    }

    /** @param array<string, mixed> $config */
    public static function bindStandIns($app, array $config): void
    {
        $app->singleton(
            \ClarionApp\TelegramIntegration\Services\TelegramApiFactory::class,
            fn () => new LiveTelegramApiFactory((string) $config['telegram_url']),
        );
        $app->singleton(
            \Laravel\Passport\PersonalAccessTokenFactory::class,
            fn () => new LiveTokenFactory((string) $config['app_key']),
        );
    }
}
