<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\Support\SourceClassScan;
use Tests\TestCase;

/**
 * What the container hands a class whose constructor has a parameter typed
 * with a class or interface and defaulting to null stays what the Laravel 11
 * line of this package got, recorded in
 * tests/Fixtures/upgrade/container-resolution.json.
 *
 * Laravel 11 built such a parameter whenever it could; later lines pass the
 * default (null) unless the class is bound. A class resolved through the
 * container then quietly loses its collaborator (an AgentLoopStreamHandler
 * with no MetricsRecorder records no usage, so spend ceilings never trip).
 * Each parameter must arrive non-null, of the same class, exactly when it did
 * on 11, and null exactly when it was null there.
 *
 * Whether a class was bound when recorded (`bound`) is not compared: binding
 * a class is how its parity is kept.
 */
class ContainerResolutionParityTest extends TestCase
{
    use SourceClassScan;

    /**
     * The classes scanned are the recorded ones, with the same parameters: a
     * class gaining such a parameter, or a new class with one, fails here
     * until it is recorded (regenerated on Laravel 11) or excluded with its
     * reason.
     */
    #[Test]
    public function the_classes_with_a_null_defaulting_class_parameter_are_the_recorded_ones(): void
    {
        $fixture = self::containerResolutionFixture();

        $recorded = [];
        foreach ($fixture['classes'] as $entry) {
            $recorded[$entry['class']] = array_map(
                fn (array $parameter) => ['parameter' => $parameter['parameter'], 'position' => $parameter['position'], 'type' => $parameter['type']],
                $entry['parameters'],
            );
        }
        $excluded = array_column($fixture['excluded'], 'class');

        $found = self::constructorsWithNullClassDefaults();

        $expectedNames = array_merge(array_keys($recorded), $excluded);
        sort($expectedNames, SORT_STRING);
        $this->assertSame($expectedNames, array_keys($found), 'every class with such a constructor parameter is either recorded or excluded with its reason');

        foreach ($recorded as $class => $parameters) {
            $this->assertSame($parameters, $found[$class], "{$class}: the same null-defaulting class parameters as when recorded");
        }
    }

    /** @return array<string, array{0: string, 1: list<array<string, mixed>>}> */
    public static function recordedClasses(): array
    {
        $sets = [];
        foreach (self::containerResolutionFixture()['classes'] as $entry) {
            $sets[$entry['class']] = [$entry['class'], $entry['parameters']];
        }

        return $sets;
    }

    /** @param list<array{parameter: string, position: int, type: string, non_null: bool, class: ?string}> $parameters */
    #[Test]
    #[DataProvider('recordedClasses')]
    public function the_container_hands_each_parameter_what_it_handed_on_laravel_11(string $class, array $parameters): void
    {
        $instance = $this->app->make($class);
        $reflection = new ReflectionClass($class);

        $expected = [];
        $arrived = [];
        foreach ($parameters as $parameter) {
            $property = $reflection->getProperty($parameter['parameter']);
            $value = $property->isInitialized($instance) ? $property->getValue($instance) : null;

            $expected[$parameter['parameter']] = ['non_null' => $parameter['non_null'], 'class' => $parameter['class']];
            $arrived[$parameter['parameter']] = ['non_null' => $value !== null, 'class' => is_object($value) ? get_class($value) : null];
        }

        $this->assertSame($expected, $arrived, "what {$class} receives from the container, per parameter");
    }
}
