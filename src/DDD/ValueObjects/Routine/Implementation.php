<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects\Routine;

/**
 * @property-read string $Language
 * @property-read string $ObjectFile
 * @property-read string $Source
 */
final readonly class Implementation
{
    /**
     * @param string $source The code, or for the languages c and internal the name of the C function (link symbol).
     * @param string $objectFile The library with the C function, empty for all languages but c.
     */
    public function __construct(private string $language, private string $source, private string $objectFile = '')
    {
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'Language' => $this->language,
            'ObjectFile' => $this->objectFile,
            'Source' => $this->source,
            default => throw new \InvalidArgumentException("Property '$name' does not exist."),
        };
    }
}
