<?php

declare(strict_types=1);

namespace Tests\Unit\DDD\ValueObjects;

use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature, Volatility};
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Routine::class)]
final class RoutineTest extends TestCase
{
    public function testProperties(): void
    {
        $signature = new Signature(schema: 'public', name: 'add_one');
        $implementation = new Implementation(language: 'sql', source: 'SELECT 1');
        $attributes = self::attributes();
        $routine = new Routine(
            oid: 16_384,
            signature: $signature,
            returns: 'integer',
            owner: 'alice',
            implementation: $implementation,
            attributes: $attributes,
            comment: 'Adds one',
        );

        self::assertSame(16_384, $routine->Oid);
        self::assertSame($signature, $routine->Signature);
        self::assertSame('integer', $routine->Returns);
        self::assertSame('alice', $routine->Owner);
        self::assertSame($implementation, $routine->Implementation);
        self::assertSame($attributes, $routine->Attributes);
        self::assertSame('Adds one', $routine->Comment);
    }

    public function testWithImplementationReplacesNothingElse(): void
    {
        $signature = new Signature(schema: 'public', name: 'add_one');
        $attributes = self::attributes();
        $routine = new Routine(
            oid: 16_384,
            signature: $signature,
            returns: 'integer',
            owner: 'alice',
            implementation: new Implementation(language: 'sql', source: 'SELECT 1'),
            attributes: $attributes,
            comment: 'Adds one',
        );
        $implementation = new Implementation(language: 'sql', source: 'SELECT 2');

        self::assertEquals(
            new Routine(16_384, $signature, 'integer', 'alice', $implementation, $attributes, 'Adds one'),
            $routine->withImplementation($implementation),
        );
        self::assertSame('SELECT 1', $routine->Implementation->Source);
    }

    public function testUnknownPropertyThrowsException(): void
    {
        $routine = new Routine(
            oid: 16_384,
            signature: new Signature(schema: 'public', name: 'add_one'),
            returns: 'integer',
            owner: 'alice',
            implementation: new Implementation(language: 'sql', source: 'SELECT 1'),
            attributes: self::attributes(),
        );

        $this->expectException(\InvalidArgumentException::class);

        $routine->__get('Name');
    }

    private static function attributes(): Attributes
    {
        return new Attributes(
            volatility: Volatility::Volatile,
            isStrict: false,
            isSecurityDefiner: false,
            executionCost: 100.0,
            resultRows: 0.0,
        );
    }
}
