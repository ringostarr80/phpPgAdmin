<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects\Routine;

/**
 * What CREATE FUNCTION sets about running a new function, besides its language and code.
 *
 * @property-read ?float $ExecutionCost
 * @property-read bool $IsSecurityDefiner
 * @property-read bool $IsStrict
 * @property-read bool $IsWindow
 * @property-read ?float $ResultRows
 * @property-read Volatility $Volatility
 */
final readonly class Options
{
    /**
     * @param bool $isStrict Whether it returns NULL for a NULL argument without being called.
     * @param bool $isSecurityDefiner Whether it runs with the privileges of its owner instead of those of its caller.
     * @param bool $isWindow Whether it is a window function, which only the languages c and internal can implement.
     * @param ?float $executionCost The estimated cost, in units of cpu_operator_cost. Null leaves the default of
     *                              PostgreSQL, which depends on the language.
     * @param ?float $resultRows The estimated number of rows of a function that returns a set. Null leaves the
     *                           default of PostgreSQL.
     */
    public function __construct(
        private Volatility $volatility = Volatility::Volatile,
        private bool $isStrict = false,
        private bool $isSecurityDefiner = false,
        private bool $isWindow = false,
        private ?float $executionCost = null,
        private ?float $resultRows = null,
    ) {
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'ExecutionCost' => $this->executionCost,
            'IsSecurityDefiner' => $this->isSecurityDefiner,
            'IsStrict' => $this->isStrict,
            'IsWindow' => $this->isWindow,
            'ResultRows' => $this->resultRows,
            'Volatility' => $this->volatility,
            default => throw new \InvalidArgumentException("Property '$name' does not exist."),
        };
    }
}
