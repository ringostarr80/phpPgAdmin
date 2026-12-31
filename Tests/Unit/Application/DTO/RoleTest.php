<?php

declare(strict_types=1);

namespace Tests\Unit\Application\DTO;

use PhpPgAdmin\Application\DTO\Role as DTORole;
use PhpPgAdmin\DDD\ValueObjects\Role\Expiry;
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;

#[CoversMethod(DTORole::class, 'createFromDbArray')]
#[CoversMethod(DTORole::class, 'createFromFormRequest')]
final class RoleTest extends TestCase
{
    private const VALID_DB_ARRAY = [
        'rolcanlogin' => true,
        'rolconnlimit' => -1,
        'rolcreatedb' => false,
        'rolcreaterole' => false,
        'rolinherit' => true,
        'rolname' => 'auditor',
        'rolsuper' => false,
        'rolvaliduntil' => null,
    ];

    #[TestWith(['2031-12-31T23:59:59.123456+01:00'])]
    #[TestWith(['0044-03-15T00:00:00+00:53:28 BC'])]
    #[TestWith(['-infinity'])]
    public function testCreateFromDbArrayKeepsTheExpiryAsItIs(string $expiry): void
    {
        $role = DTORole::createFromDbArray(['rolvaliduntil' => $expiry] + self::VALID_DB_ARRAY);

        self::assertSame($expiry, (string)$role->Expires);
    }

    #[TestWith([null])]
    #[TestWith(['infinity'])]
    public function testCreateFromDbArrayGivesNoExpiryForAPasswordThatNeverExpires(?string $expiry): void
    {
        $role = DTORole::createFromDbArray(['rolvaliduntil' => $expiry] + self::VALID_DB_ARRAY);

        self::assertNull($role->Expires);
    }

    /**
     * PostgreSQL then says what is wrong with an entry that is no date.
     */
    #[TestWith(['2031-02-03T04:05'])]
    #[TestWith(['0'])]
    #[TestWith(['tomorrow at noon'])]
    public function testCreateFromFormRequestTakesTheEnteredExpiryAsItIs(string $entered): void
    {
        $_POST = ['formExpires' => $entered];

        self::assertSame($entered, (string)DTORole::createFromFormRequest()->Expires);
    }

    #[TestWith([[]])]
    #[TestWith([['formExpires' => '']])]
    public function testCreateFromFormRequestGivesNoExpiryWithoutAnEntry(mixed $post): void
    {
        self::assertIsArray($post);
        $_POST = $post;

        self::assertNull(DTORole::createFromFormRequest()->Expires);
    }

    #[TestWith(['2031-12-31T23:59:59.123456+01:00', '2031-12-31T23:59'])]
    #[TestWith(['-infinity', ''])]
    #[TestWith(['0044-03-15T00:00:00+00:53:28 BC', ''])]
    #[TestWith(['12000-01-02T03:04:00+01:00', ''])]
    public function testCreateFromFormRequestKeepsTheStoredExpiryThatWasNotEdited(string $stored, string $shown): void
    {
        $_POST = ['formExpires' => $shown];

        $role = DTORole::createFromFormRequest(storedExpiry: new Expiry($stored));

        self::assertSame($stored, (string)$role->Expires);
    }

    #[TestWith(['2031-12-31T23:59:59+01:00'])]
    #[TestWith(['-infinity'])]
    public function testCreateFromFormRequestReplacesTheStoredExpiryWithTheEnteredOne(string $stored): void
    {
        $_POST = ['formExpires' => '2032-02-03T04:05'];

        $role = DTORole::createFromFormRequest(storedExpiry: new Expiry($stored));

        self::assertSame('2032-02-03T04:05', (string)$role->Expires);
    }

    public function testCreateFromFormRequestGivesNoExpiryWhenTheShownOneWasCleared(): void
    {
        $_POST = ['formExpires' => ''];

        $role = DTORole::createFromFormRequest(storedExpiry: new Expiry('2031-12-31T23:59:59+01:00'));

        self::assertNull($role->Expires);
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [];
        $_POST = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_POST = [];
    }
}
