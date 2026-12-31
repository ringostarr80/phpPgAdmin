<?php

declare(strict_types=1);

namespace Tests\Unit\Application\DTO;

use PhpPgAdmin\Application\DTO\Routine as DTORoutine;
use PhpPgAdmin\DDD\ValueObjects\Routine\Volatility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DTORoutine::class)]
final class RoutineTest extends TestCase
{
    /**
     * A C function, as it is the only kind that has a value in every field.
     */
    private const ROW = [
        'arguments' => 'a integer DEFAULT 1',
        'argument_types' => 'integer',
        'comment' => 'Adds one',
        'identity_arguments' => 'IN integer',
        'lanname' => 'c',
        'nspname' => 'public',
        'oid' => 16_384,
        'owner' => 'alice',
        'probin' => '$libdir/math',
        'procost' => 0.5,
        'proisstrict' => true,
        'proname' => 'add_one',
        'prorows' => 20.0,
        'prosecdef' => false,
        'returns' => 'SETOF integer',
        'source' => 'add_one_symbol',
        'volatility' => 'STABLE',
    ];

    public function testCreateFromDbArray(): void
    {
        $routine = DTORoutine::createFromDbArray(self::ROW);

        self::assertSame(16_384, $routine->Oid);
        self::assertSame('public', $routine->Signature->Schema);
        self::assertSame('add_one', $routine->Signature->Name);
        self::assertSame('integer', $routine->Signature->ArgumentTypes);
        self::assertSame('a integer DEFAULT 1', $routine->Signature->Arguments);
        self::assertSame('IN integer', $routine->Signature->IdentityArguments);
        self::assertSame('SETOF integer', $routine->Returns);
        self::assertSame('alice', $routine->Owner);
        self::assertSame('Adds one', $routine->Comment);
        self::assertSame('c', $routine->Implementation->Language);
        self::assertSame('add_one_symbol', $routine->Implementation->Source);
        self::assertSame('$libdir/math', $routine->Implementation->ObjectFile);
        self::assertSame(Volatility::Stable, $routine->Attributes->Volatility);
        self::assertTrue($routine->Attributes->IsStrict);
        self::assertFalse($routine->Attributes->IsSecurityDefiner);
        self::assertSame(0.5, $routine->Attributes->ExecutionCost);
        self::assertSame(20.0, $routine->Attributes->ResultRows);
    }

    public function testCreateFromDbArrayTakesNullForWhatARoutineDoesNotHave(): void
    {
        // Like a procedure without a comment.
        $routine = DTORoutine::createFromDbArray(
            array_merge(self::ROW, ['comment' => null, 'probin' => null, 'returns' => null]),
        );

        self::assertSame('', $routine->Comment);
        self::assertSame('', $routine->Implementation->ObjectFile);
        self::assertSame('', $routine->Returns);
    }

    public function testCreateFromDbArrayTakesNumbersAsStrings(): void
    {
        // PDO gives them like this before PHP 8.4.
        $routine = DTORoutine::createFromDbArray(array_merge(self::ROW, ['procost' => '0.5', 'prorows' => '20']));

        self::assertSame(0.5, $routine->Attributes->ExecutionCost);
        self::assertSame(20.0, $routine->Attributes->ResultRows);
    }

    public function testCreateFromDbArrayTakesInfinityAsAString(): void
    {
        // PostgreSQL has it for numbers beyond the range of real, and PDO gives it like this before PHP 8.4.
        $routine = DTORoutine::createFromDbArray(
            array_merge(self::ROW, ['procost' => 'Infinity', 'prorows' => 'Infinity']),
        );

        self::assertSame(INF, $routine->Attributes->ExecutionCost);
        self::assertSame(INF, $routine->Attributes->ResultRows);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidDbArrays')]
    public function testCreateFromDbArrayRejectsInvalidData(array $data, string $expectedMessage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        DTORoutine::createFromDbArray($data);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidDbArrays(): iterable
    {
        $optional = ['comment', 'probin', 'returns'];

        foreach (array_diff(array_keys(self::ROW), $optional) as $field) {
            $data = self::ROW;
            unset($data[$field]);

            yield "missing {$field}" => [$data, "Missing field '{$field}'"];
        }

        $wrongValues = [
            'comment' => [1, 'string'],
            'oid' => ['16384', 'int'],
            'procost' => ['cheap', 'numeric'],
            'proisstrict' => ['t', 'bool'],
            'proname' => [1, 'string'],
        ];

        foreach ($wrongValues as $field => [$value, $type]) {
            yield "{$field} not {$type}" => [
                array_merge(self::ROW, [$field => $value]),
                "Type of field '{$field}' is not {$type}.",
            ];
        }
    }
}
