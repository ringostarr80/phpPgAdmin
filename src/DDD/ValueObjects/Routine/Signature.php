<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects\Routine;

/**
 * Tells a routine from the others, as several of them can have the same name with different arguments.
 *
 * @property-read string $Arguments
 * @property-read string $ArgumentTypes
 * @property-read string $IdentityArguments
 * @property-read string $Name
 * @property-read string $Schema
 */
final readonly class Signature implements \Stringable
{
    /**
     * @param string $argumentTypes Only the types of the arguments that a call passes.
     * @param string $arguments All of them as in CREATE FUNCTION, with their modes, names, types and default values.
     * @param string $identityArguments The types of the input arguments, which is SQL that names the routine in
     *                                  statements like DROP ROUTINE. Each has IN before it, as PostgreSQL also
     *                                  compares types without a mode with the OUT arguments of procedures, and could
     *                                  find two routines then.
     */
    public function __construct(
        private string $schema,
        private string $name,
        private string $argumentTypes = '',
        private string $arguments = '',
        private string $identityArguments = '',
    ) {
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'Arguments' => $this->arguments,
            'ArgumentTypes' => $this->argumentTypes,
            'IdentityArguments' => $this->identityArguments,
            'Name' => $this->name,
            'Schema' => $this->schema,
            default => throw new \InvalidArgumentException("Property '$name' does not exist."),
        };
    }

    /**
     * The short form for lists and messages.
     */
    #[\Override]
    public function __toString(): string
    {
        return "{$this->name} ({$this->argumentTypes})";
    }
}
