<?php

/**
 * The live installation's console: queue workers, the scheduler and its
 * commands all run through here, so they use the framework's own entry points.
 * It never migrates and never seeds.
 */

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Tests\RealProcess\Support\LiveApplication;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';

// Scheduled commands start `php <ARTISAN_BINARY> <command>`: make that this script.
if (!defined('ARTISAN_BINARY')) {
    define('ARTISAN_BINARY', __FILE__);
}

$configPath = getenv('LIVE_CONFIG') ?: '';
if ($configPath === '' || !is_file($configPath)) {
    fwrite(STDERR, "live installation refused: LIVE_CONFIG is not set\n");
    exit(LiveApplication::REFUSED_EXIT_CODE);
}

$app = LiveApplication::boot($configPath);

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$input = new ArgvInput();
$status = $kernel->handle($input, new ConsoleOutput());
$kernel->terminate($input, $status);

exit($status);
