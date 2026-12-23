<?php

declare(strict_types=1);

namespace Tests\Unit\DDD\ValueObjects\Routine;

use PhpPgAdmin\DDD\ValueObjects\Routine\{Options, Volatility};
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Options::class)]
final class OptionsTest extends TestCase
{
    public function testDefaultsAreThoseOfPostgreSql(): void
    {
        $options = new Options();

        self::assertSame(Volatility::Volatile, $options->Volatility);
        self::assertFalse($options->IsStrict);
        self::assertFalse($options->IsSecurityDefiner);
        self::assertFalse($options->IsWindow);
        self::assertNull($options->ExecutionCost);
        self::assertNull($options->ResultRows);
    }

    public function testProperties(): void
    {
        $options = new Options(
            volatility: Volatility::Immutable,
            isStrict: true,
            isSecurityDefiner: true,
            isWindow: true,
            executionCost: 0.5,
            resultRows: 20.0,
        );

        self::assertSame(Volatility::Immutable, $options->Volatility);
        self::assertTrue($options->IsStrict);
        self::assertTrue($options->IsSecurityDefiner);
        self::assertTrue($options->IsWindow);
        self::assertSame(0.5, $options->ExecutionCost);
        self::assertSame(20.0, $options->ResultRows);
    }

    public function testUnknownPropertyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Options())->__get('Owner');
    }
}
