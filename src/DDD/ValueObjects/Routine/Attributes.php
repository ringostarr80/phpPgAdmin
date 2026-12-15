<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects\Routine;

/**
 * What CREATE FUNCTION tells PostgreSQL about running a function.
 *
 * @property-read float $ExecutionCost
 * @property-read bool $IsSecurityDefiner
 * @property-read bool $IsStrict
 * @property-read float $ResultRows
 * @property-read Volatility $Volatility
 */
final readonly class Attributes
{
    /**
     * @param bool $isStrict Whether it returns NULL for a NULL argument without being called.
     * @param bool $isSecurityDefiner Whether it runs with the privileges of its owner instead of those of its caller.
     * @param float $executionCost The estimated cost, in units of cpu_operator_cost.
     * @param float $resultRows The estimated number of rows, 0 for a function that does not return a set.
     */
    public function __construct(
        private Volatility $volatility,
        private bool $isStrict,
        private bool $isSecurityDefiner,
        private float $executionCost,
        private float $resultRows,
    ) {
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'ExecutionCost' => $this->executionCost,
            'IsSecurityDefiner' => $this->isSecurityDefiner,
            'IsStrict' => $this->isStrict,
            'ResultRows' => $this->resultRows,
            'Volatility' => $this->volatility,
            default => throw new \InvalidArgumentException("Property '$name' does not exist."),
        };
    }
}
