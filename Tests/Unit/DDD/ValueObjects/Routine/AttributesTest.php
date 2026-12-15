<?php

declare(strict_types=1);

namespace Tests\Unit\DDD\ValueObjects\Routine;

use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Volatility};
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Attributes::class)]
final class AttributesTest extends TestCase
{
    public function testProperties(): void
    {
        $attributes = self::attributes();

        self::assertSame(Volatility::Stable, $attributes->Volatility);
        self::assertTrue($attributes->IsStrict);
        self::assertFalse($attributes->IsSecurityDefiner);
        self::assertSame(0.5, $attributes->ExecutionCost);
        self::assertSame(20.0, $attributes->ResultRows);
    }

    public function testUnknownPropertyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::attributes()->__get('Owner');
    }

    private static function attributes(): Attributes
    {
        return new Attributes(
            volatility: Volatility::Stable,
            isStrict: true,
            isSecurityDefiner: false,
            executionCost: 0.5,
            resultRows: 20.0,
        );
    }
}
