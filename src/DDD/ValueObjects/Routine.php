<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects;

use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature};

/**
 * A function, window function or procedure. "Routine" is the word of SQL for all of them, and PHP reserves "function".
 *
 * @property-read Attributes $Attributes
 * @property-read string $Comment
 * @property-read Implementation $Implementation
 * @property-read int $Oid
 * @property-read string $Owner
 * @property-read string $Returns
 * @property-read Signature $Signature
 */
final readonly class Routine
{
    /**
     * @param string $returns Empty for a procedure, which returns nothing.
     */
    public function __construct(
        private int $oid,
        private Signature $signature,
        private string $returns,
        private string $owner,
        private Implementation $implementation,
        private Attributes $attributes,
        private string $comment = '',
    ) {
    }

    public function withImplementation(Implementation $implementation): self
    {
        return new self(
            $this->oid,
            $this->signature,
            $this->returns,
            $this->owner,
            $implementation,
            $this->attributes,
            $this->comment,
        );
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'Attributes' => $this->attributes,
            'Comment' => $this->comment,
            'Implementation' => $this->implementation,
            'Oid' => $this->oid,
            'Owner' => $this->owner,
            'Returns' => $this->returns,
            'Signature' => $this->signature,
            default => throw new \InvalidArgumentException("Property '$name' does not exist."),
        };
    }
}
