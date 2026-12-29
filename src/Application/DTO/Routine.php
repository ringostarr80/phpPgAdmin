<?php

declare(strict_types=1);

namespace PhpPgAdmin\Application\DTO;

use PhpPgAdmin\DDD\ValueObjects\Routine as ValueObjectRoutine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature, Volatility};

abstract readonly class Routine
{
    /**
     * @param array<mixed> $data A row of PhpPgAdminConnection::getRoutines().
     */
    public static function createFromDbArray(array $data): ValueObjectRoutine
    {
        return new ValueObjectRoutine(
            oid: self::int($data, 'oid'),
            signature: new Signature(
                schema: self::string($data, 'nspname'),
                name: self::string($data, 'proname'),
                argumentTypes: self::string($data, 'argument_types'),
                arguments: self::string($data, 'arguments'),
                identityArguments: self::string($data, 'identity_arguments'),
            ),
            returns: self::stringOrEmpty($data, 'returns'),
            owner: self::string($data, 'owner'),
            implementation: new Implementation(
                language: self::string($data, 'lanname'),
                source: self::string($data, 'source'),
                objectFile: self::stringOrEmpty($data, 'probin'),
            ),
            attributes: new Attributes(
                volatility: Volatility::from(self::string($data, 'volatility')),
                isStrict: self::bool($data, 'proisstrict'),
                isSecurityDefiner: self::bool($data, 'prosecdef'),
                executionCost: self::float($data, 'procost'),
                resultRows: self::float($data, 'prorows'),
            ),
            comment: self::stringOrEmpty($data, 'comment'),
        );
    }

    /**
     * @param array<mixed> $data
     */
    private static function bool(array $data, string $field): bool
    {
        $value = self::value($data, $field);

        return is_bool($value)
            ? $value
            : throw new \InvalidArgumentException("Type of field '{$field}' is not bool.");
    }

    /**
     * PDO gives the floating-point numbers of PostgreSQL as strings before PHP 8.4, also Infinity.
     *
     * @param array<mixed> $data
     */
    private static function float(array $data, string $field): float
    {
        $value = self::value($data, $field);

        return match (true) {
            $value === 'Infinity' => INF,
            is_numeric($value) => (float)$value,
            default => throw new \InvalidArgumentException("Type of field '{$field}' is not numeric."),
        };
    }

    /**
     * @param array<mixed> $data
     */
    private static function int(array $data, string $field): int
    {
        $value = self::value($data, $field);

        return is_int($value)
            ? $value
            : throw new \InvalidArgumentException("Type of field '{$field}' is not int.");
    }

    /**
     * @param array<mixed> $data
     */
    private static function string(array $data, string $field): string
    {
        $value = self::value($data, $field);

        return is_string($value)
            ? $value
            : throw new \InvalidArgumentException("Type of field '{$field}' is not string.");
    }

    /**
     * For the fields that are NULL when a routine does not have them.
     *
     * @param array<mixed> $data
     */
    private static function stringOrEmpty(array $data, string $field): string
    {
        return isset($data[$field])
            ? self::string($data, $field)
            : '';
    }

    /**
     * @param array<mixed> $data
     */
    private static function value(array $data, string $field): mixed
    {
        return $data[$field]
            ?? throw new \InvalidArgumentException("Missing field '{$field}' in data for Routine value object.");
    }
}
