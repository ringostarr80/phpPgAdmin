<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Most methods that take a password throw no exception of their own, so this looks at their parameters instead of at a
 * stack trace.
 */
#[CoversNothing]
final class PasswordParametersTest extends TestCase
{
    private const SOURCE_DIRECTORY = __DIR__ . '/../../src/';

    public function testEveryPasswordInPlainTextIsHiddenInStackTraces(): void
    {
        $hidden = [];
        $shown = [];

        foreach (self::passwordParameters() as $name => $parameter) {
            if ($parameter->getAttributes(\SensitiveParameter::class) === []) {
                $shown[] = $name;
            } else {
                $hidden[] = $name;
            }
        }

        self::assertSame([], $shown);
        // Without a parameter, the test would not look at the code any more.
        self::assertNotSame([], $hidden);
    }

    /**
     * @return array<string, \ReflectionParameter>
     */
    private static function passwordParameters(): array
    {
        $parameters = [];

        foreach (self::classes() as $class) {
            foreach ($class->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();

                    // The value object Password is no plain text: a trace shows only its class.
                    if (
                        !$type instanceof \ReflectionNamedType
                        || $type->getName() !== 'string'
                        || stripos($parameter->getName(), 'password') === false
                    ) {
                        continue;
                    }

                    $name = "{$method->class}::{$method->getName()}(\${$parameter->getName()})";
                    $parameters[$name] = $parameter;
                }
            }
        }

        return $parameters;
    }

    /**
     * @return list<\ReflectionClass<object>>
     */
    private static function classes(): array
    {
        $classes = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::SOURCE_DIRECTORY, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = substr($file->getPathname(), strlen(self::SOURCE_DIRECTORY), -strlen('.php'));
            $class = 'PhpPgAdmin\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $path);
            self::assertTrue(class_exists($class) || interface_exists($class) || trait_exists($class), $class);
            $classes[] = new \ReflectionClass($class);
        }

        return $classes;
    }
}
