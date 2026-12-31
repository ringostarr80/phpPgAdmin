<?php

declare(strict_types=1);

namespace Tests\Unit\DDD\ValueObjects\Routine;

use PhpPgAdmin\DDD\ValueObjects\Routine\Signature;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Signature::class)]
final class SignatureTest extends TestCase
{
    public function testPropertiesAndShortForm(): void
    {
        $signature = new Signature(
            schema: 'public',
            name: 'add_numbers',
            argumentTypes: 'integer, integer',
            arguments: 'a integer, b integer DEFAULT 2',
            identityArguments: 'IN integer, IN integer',
        );

        self::assertSame('add_numbers (integer, integer)', (string)$signature);
        self::assertSame('public', $signature->Schema);
        self::assertSame('add_numbers', $signature->Name);
        self::assertSame('integer, integer', $signature->ArgumentTypes);
        self::assertSame('a integer, b integer DEFAULT 2', $signature->Arguments);
        self::assertSame('IN integer, IN integer', $signature->IdentityArguments);
    }

    public function testTheShortFormWithoutArgumentsHasEmptyParentheses(): void
    {
        self::assertSame('refresh ()', (string)new Signature(schema: 'public', name: 'refresh'));
    }

    public function testUnknownPropertyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Signature(schema: 'public', name: 'refresh'))->__get('Owner');
    }
}
