<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects\Role;

/**
 * When the password of a role expires. A role whose password never expires has none.
 */
final readonly class Expiry implements \Stringable
{
    /**
     * Not parsed: PostgreSQL has dates that PHP cannot parse or changes, like -infinity and those before Christ.
     *
     * @param string $expiry In ISO 8601, which PostgreSQL takes with every DateStyle, or -infinity.
     */
    public function __construct(private string $expiry)
    {
    }

    /**
     * The date for an input of the type datetime-local, to the minute and without the time zone.
     *
     * @return string Empty for a date that the input cannot show: -infinity, or one outside of the years 1 to 9999.
     */
    public function toInputValue(): string
    {
        return preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(?!.* BC$)/', $this->expiry, $matches) === 1
            ? $matches[0]
            : '';
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->expiry;
    }
}
