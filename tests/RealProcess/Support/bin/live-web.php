<?php

/**
 * The live installation's web front, run under `php -S` as its router (the
 * stand-in for php-fpm). Every request boots the installation and goes through
 * the HTTP kernel. A kill of this process kills any request in flight.
 */

use Illuminate\Http\Request;
use Tests\RealProcess\Support\LiveApplication;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';

$configPath = getenv('LIVE_CONFIG') ?: '';
if ($configPath === '' || !is_file($configPath)) {
    http_response_code(500);
    fwrite(STDERR, "live installation refused: LIVE_CONFIG is not set\n");
    exit(LiveApplication::REFUSED_EXIT_CODE);
}

$app = LiveApplication::boot($configPath);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
