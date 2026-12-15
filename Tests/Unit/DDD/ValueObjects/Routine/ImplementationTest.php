<?php

declare(strict_types=1);

namespace Tests\Unit\DDD\ValueObjects\Routine;

use PhpPgAdmin\DDD\ValueObjects\Routine\Implementation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Implementation::class)]
final class ImplementationTest extends TestCase
{
    public function testProperties(): void
    {
        $implementation = new Implementation(
            language: 'c',
            source: 'plpgsql_call_handler',
            objectFile: '$libdir/plpgsql',
        );

        self::assertSame('c', $implementation->Language);
        self::assertSame('plpgsql_call_handler', $implementation->Source);
        self::assertSame('$libdir/plpgsql', $implementation->ObjectFile);
    }

    public function testUnknownPropertyThrowsException(): void
    {
        $implementation = new Implementation(language: 'sql', source: 'SELECT 1');

        $this->expectException(\InvalidArgumentException::class);

        $implementation->__get('Owner');
    }
}
