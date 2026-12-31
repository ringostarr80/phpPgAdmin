<?php

declare(strict_types=1);

namespace Tests\Unit\DDD\ValueObjects\Role;

use PhpPgAdmin\DDD\ValueObjects\Role\Expiry;
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;

#[CoversClass(Expiry::class)]
final class ExpiryTest extends TestCase
{
    #[TestWith(['2031-12-31T23:59:59.123456+01:00'])]
    #[TestWith(['0044-03-15T00:00:00+00:53:28 BC'])]
    #[TestWith(['-infinity'])]
    public function testTheExpiryIsKeptAsItIs(string $expiry): void
    {
        self::assertSame($expiry, (string)new Expiry($expiry));
    }

    #[TestWith(['2031-12-31T23:59:59.123456+01:00', '2031-12-31T23:59'])]
    #[TestWith(['0044-03-15T00:00:00+00:53:28', '0044-03-15T00:00'])]
    #[TestWith(['2031-02-03T04:05', '2031-02-03T04:05'])]
    public function testTheInputShowsTheDateToTheMinute(string $expiry, string $inputValue): void
    {
        self::assertSame($inputValue, (new Expiry($expiry))->toInputValue());
    }

    #[TestWith(['-infinity'])]
    #[TestWith(['0044-03-15T00:00:00+00:53:28 BC'])]
    #[TestWith(['12000-01-02T03:04:00+01:00'])]
    public function testTheInputStaysEmptyForADateThatItCannotShow(string $expiry): void
    {
        self::assertSame('', (new Expiry($expiry))->toInputValue());
    }
}
