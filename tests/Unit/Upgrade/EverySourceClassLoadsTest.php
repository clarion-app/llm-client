<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\SourceClassScan;

/**
 * Every class, interface, trait and enum under src/ loads on the framework
 * line the tests run on. A method whose signature no longer matches the
 * framework class or interface it overrides or implements is a fatal error
 * when its class loads, whether or not any test uses that class.
 *
 * The files are found by name only. Migrations/ and Routes.php are not
 * classes. The controllers extend the host application's
 * App\Http\Controllers\Controller, which is stubbed here as the package's
 * test case stubs it.
 *
 * A fatal error ends the process that loads the class, so the classes are
 * first loaded in a separate PHP process, which reports the file it died on
 * and is started again after it. A file that killed that process fails its
 * own data set with PHP's message, and is never loaded here; every other
 * file is then loaded in this process too.
 */
class EverySourceClassLoadsTest extends TestCase
{
    use SourceClassScan;

    /** PHP's last words for each class that ended the loading process. @var array<class-string, string>|null */
    private static ?array $fatal = null;

    private const LOADER = <<<'PHP'
        require $argv[1];
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }
        foreach (json_decode(stream_get_contents(STDIN), true) as $class) {
            fwrite(STDOUT, "loading {$class}\n");
            $loaded = class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
            fwrite(STDOUT, ($loaded ? 'loaded' : 'missing')." {$class}\n");
        }
        PHP;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }
    }

    /** @return array<string, array{0: string}> */
    public static function sourceFiles(): array
    {
        $sets = [];
        foreach (self::sourceClassFiles() as $relative => $class) {
            $sets[$relative] = [$class];
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('sourceFiles')]
    public function the_file_loads_as_the_class_it_is_named_after(string $class): void
    {
        $fatal = self::fatalErrors();
        $this->assertArrayNotHasKey($class, $fatal, "{$class} loads without a fatal error: ".($fatal[$class] ?? ''));

        $this->assertTrue(
            class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class),
            "{$class} loads",
        );
    }

    /**
     * Loads every source class in a separate process, starting again after
     * each class that ends it.
     *
     * @return array<class-string, string>
     */
    private static function fatalErrors(): array
    {
        if (self::$fatal !== null) {
            return self::$fatal;
        }

        $fatal = [];
        $remaining = array_values(self::sourceClassFiles());
        while ($remaining !== []) {
            $process = new Process(
                [PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-d', 'error_reporting='.E_ALL, '-r', self::LOADER, dirname(__DIR__, 3).'/vendor/autoload.php'],
                null,
                null,
                json_encode($remaining, JSON_THROW_ON_ERROR),
                120,
            );
            $process->run();
            $output = $process->getOutput();

            // The class being loaded when the process ended, if any.
            $loading = null;
            foreach (explode("\n", $output) as $line) {
                if (str_starts_with($line, 'loading ')) {
                    $loading = substr($line, 8);
                } elseif (str_starts_with($line, 'loaded ') || str_starts_with($line, 'missing ')) {
                    $loading = null;
                }
            }

            if ($process->isSuccessful()) {
                break;
            }
            if ($loading === null) {
                $fatal[$remaining[0]] = 'the loading process failed before any class: '.trim($output.$process->getErrorOutput());
                $loading = $remaining[0];
            } else {
                $after = substr($output, (int) strrpos($output, "loading {$loading}\n") + strlen("loading {$loading}\n"));
                $fatal[$loading] = trim($after.$process->getErrorOutput());
            }

            $index = array_search($loading, $remaining, true);
            $remaining = array_slice($remaining, $index + 1);
        }

        return self::$fatal = $fatal;
    }
}
