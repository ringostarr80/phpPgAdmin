<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects\Routine;

/**
 * What the optimizer may assume about the results of a function, as the keywords of CREATE FUNCTION.
 */
enum Volatility: string
{
    case Immutable = 'IMMUTABLE';
    case Stable = 'STABLE';
    case Volatile = 'VOLATILE';
}
