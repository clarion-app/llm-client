<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SourceClassScan;
use Tests\TestCase;

/**
 * The job, command and controller methods that the framework calls with
 * injected arguments and that have a parameter typed with a class or
 * interface and defaulting to null. When the framework calls such a method,
 * Laravel 11 built the parameter whenever it could; later lines pass null,
 * so each method must fill it itself (`$x ?? app(Type::class)`).
 *
 * The list is the one recorded on Laravel 11, under `methods` in
 * tests/Fixtures/upgrade/container-resolution.json: a method gaining such a
 * parameter fails here until it is checked and the fixture regenerated on
 * Laravel 11. Each listed type must be buildable by the container, which is
 * what the method's own fallback relies on. No method is called; how each
 * one behaves with the parameter left null is pinned by its own tests.
 * Constructors are ContainerResolutionParityTest's.
 */
class ContainerDefaultsInventoryTest extends TestCase
{
    use SourceClassScan;

    #[Test]
    public function the_methods_with_a_null_defaulting_class_parameter_are_the_recorded_ones(): void
    {
        $this->assertSame(
            self::containerResolutionFixture()['methods'],
            self::methodsWithNullClassDefaults(),
            'every handle(), __invoke() and controller action with a null-defaulting class parameter is one recorded on Laravel 11',
        );
    }

    /** @return array<string, array{0: string}> */
    public static function recordedParameterTypes(): array
    {
        $sets = [];
        foreach (self::containerResolutionFixture()['methods'] as $method) {
            $sets["{$method['class']}::{$method['method']}() \${$method['parameter']}"] = [$method['type']];
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('recordedParameterTypes')]
    public function the_container_builds_the_type_a_method_falls_back_to(string $type): void
    {
        $this->assertInstanceOf($type, $this->app->make($type));
    }
}
