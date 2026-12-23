<?php

namespace Tests\Support;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;

/**
 * Finds this package's classes by the names of the PSR-4 files under src/,
 * and, by reflection, the constructor and method parameters typed with a
 * class or interface and defaulting to null. The same rules as the ones
 * written under `rules` in tests/Fixtures/upgrade/container-resolution.json,
 * which the Laravel 11 line of this package was scanned with.
 *
 * Only file names are read, never file contents.
 */
trait SourceClassScan
{
    /**
     * Every PSR-4 class file under src/ with the class name it declares,
     * Migrations/ and Routes.php left out, sorted by class name. Nothing is
     * loaded.
     *
     * @return array<string, class-string> relative path => class name
     */
    private static function sourceClassFiles(): array
    {
        $src = dirname(__DIR__, 2).'/src';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($src) + 1);
            if (!str_ends_with($relative, '.php') || str_starts_with($relative, 'Migrations/') || $relative === 'Routes.php') {
                continue;
            }
            $classes[$relative] = 'ClarionApp\\LlmClient\\'.str_replace('/', '\\', substr($relative, 0, -4));
        }
        asort($classes, SORT_STRING);

        return $classes;
    }

    /**
     * The source classes, loaded. Controllers need the host's
     * App\Http\Controllers\Controller, which the test case stubs.
     *
     * @return list<class-string>
     */
    private static function sourceClasses(): array
    {
        $classes = [];
        foreach (self::sourceClassFiles() as $relative => $class) {
            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                throw new RuntimeException("{$relative} does not load as {$class}.");
            }
            $classes[] = $class;
        }

        return $classes;
    }

    /** A parameter typed with one class or interface name (nullable or not) and defaulting to null. */
    private static function hasNullClassDefault(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && $parameter->isDefaultValueAvailable()
            && $parameter->getDefaultValue() === null;
    }

    /**
     * The instantiable source classes whose constructor has such a parameter,
     * with those parameters (name, position, type), in class order.
     *
     * @return array<class-string, list<array{parameter: string, position: int, type: string}>>
     */
    private static function constructorsWithNullClassDefaults(): array
    {
        $found = [];
        foreach (self::sourceClasses() as $class) {
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInstantiable() || $reflection->getConstructor() === null) {
                continue;
            }
            $parameters = [];
            foreach ($reflection->getConstructor()->getParameters() as $parameter) {
                if (self::hasNullClassDefault($parameter)) {
                    $parameters[] = [
                        'parameter' => $parameter->getName(),
                        'position' => $parameter->getPosition(),
                        'type' => $parameter->getType()->getName(),
                    ];
                }
            }
            if ($parameters !== []) {
                $found[$class] = $parameters;
            }
        }

        return $found;
    }

    /**
     * Every public non-static handle() and __invoke() of an instantiable
     * source class, and every public non-static method other than the
     * constructor of an instantiable class under ClarionApp\LlmClient\Controllers\,
     * declared in a ClarionApp\LlmClient\ class, with such a parameter;
     * sorted by class, method, parameter position.
     *
     * @return list<array{class: string, method: string, parameter: string, type: string}>
     */
    private static function methodsWithNullClassDefaults(): array
    {
        $found = [];
        foreach (self::sourceClasses() as $class) {
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInstantiable()) {
                continue;
            }
            $controller = str_starts_with($class, 'ClarionApp\\LlmClient\\Controllers\\');
            $methods = $reflection->getMethods(ReflectionMethod::IS_PUBLIC);
            usort($methods, fn (ReflectionMethod $a, ReflectionMethod $b) => strcmp($a->getName(), $b->getName()));
            foreach ($methods as $method) {
                if ($method->isStatic() || $method->isConstructor()
                    || !str_starts_with($method->getDeclaringClass()->getName(), 'ClarionApp\\LlmClient\\')) {
                    continue;
                }
                if (!$controller && !in_array($method->getName(), ['handle', '__invoke'], true)) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    if (self::hasNullClassDefault($parameter)) {
                        $found[] = [
                            'class' => $class,
                            'method' => $method->getName(),
                            'parameter' => $parameter->getName(),
                            'type' => $parameter->getType()->getName(),
                        ];
                    }
                }
            }
        }

        return $found;
    }

    /** @return array<string, mixed> tests/Fixtures/upgrade/container-resolution.json */
    private static function containerResolutionFixture(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__).'/Fixtures/upgrade/container-resolution.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }
}
