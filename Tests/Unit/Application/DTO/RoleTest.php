<?php

declare(strict_types=1);

namespace Tests\Unit\Application\DTO;

use PhpPgAdmin\Application\DTO\Role as DTORole;
use PhpPgAdmin\DDD\ValueObjects\Role as ValueObjectRole;
use PhpPgAdmin\DDD\ValueObjects\Role\{Expiry, Memberships};
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;

#[CoversMethod(DTORole::class, 'createFromDbArray')]
#[CoversMethod(DTORole::class, 'createFromFormRequest')]
#[CoversMethod(DTORole::class, 'createMembershipsFromFormRequest')]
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

    public function testCreateFromFormRequestKeepsTheStoredExpiryThatWasNotEdited(): void
    {
        $stored = '2031-12-31T23:59:59.123456+01:00';
        $_POST = ['formExpires' => '2031-12-31T23:59'];

        $role = DTORole::createFromFormRequest(storedExpiry: new Expiry($stored));

        self::assertSame($stored, (string)$role->Expires);
    }

    #[TestWith(['-infinity'])]
    #[TestWith(['0044-03-15T00:00:00+00:53:28 BC'])]
    #[TestWith(['12000-01-02T03:04:00+01:00'])]
    public function testCreateFromFormRequestKeepsTheExpiryOfTheCheckedCheckbox(string $expiry): void
    {
        $_POST = ['formExpires' => '', 'formKeptExpiry' => $expiry];

        self::assertSame($expiry, (string)DTORole::createFromFormRequest()->Expires);
        self::assertSame(
            $expiry,
            (string)DTORole::createFromFormRequest(storedExpiry: new Expiry($expiry))->Expires,
        );
    }

    /**
     * @param array<string, string> $checkbox What the browser posts for the checkbox next to the field, if any.
     */
    #[TestWith(['2031-12-31T23:59:59+01:00', []])]
    #[TestWith(['-infinity', ['formKeptExpiry' => '-infinity']])]
    #[TestWith(['-infinity', []])]
    public function testCreateFromFormRequestReplacesTheStoredExpiryWithTheEnteredOne(
        string $stored,
        array $checkbox,
    ): void {
        $_POST = ['formExpires' => '2032-02-03T04:05', ...$checkbox];

        $role = DTORole::createFromFormRequest(storedExpiry: new Expiry($stored));

        self::assertSame('2032-02-03T04:05', (string)$role->Expires);
    }

    #[TestWith(['2031-12-31T23:59:59+01:00'])]
    #[TestWith(['-infinity'])]
    public function testCreateFromFormRequestGivesNoExpiryWhenTheShownOneWasClearedOrUnchecked(string $stored): void
    {
        $_POST = ['formExpires' => ''];

        $role = DTORole::createFromFormRequest(storedExpiry: new Expiry($stored));

        self::assertNull($role->Expires);
    }

    public function testCreateFromFormRequestTakesThePostedFields(): void
    {
        $_POST = [
            'formCanLogin' => 'on',
            'formConnLimit' => '7',
            'formCreateDB' => 'on',
            'formCreateRole' => 'on',
            'formInherits' => 'on',
            'formSuper' => 'on',
            ValueObjectRole::FORM_ID_NAME => 'auditor',
        ];

        self::assertEquals(
            new ValueObjectRole(
                name: 'auditor',
                isSuperuser: true,
                canCreateDb: true,
                canCreateRole: true,
                canInheritRights: true,
                canLogin: true,
                connectionLimit: 7,
            ),
            DTORole::createFromFormRequest(),
        );
    }

    public function testCreateFromFormRequestTakesNothingFromTheQuery(): void
    {
        $_GET = [
            'formCanLogin' => 'on',
            'formConnLimit' => '7',
            'formCreateDB' => 'on',
            'formCreateRole' => 'on',
            'formExpires' => '2031-02-03T04:05',
            'formInherits' => 'on',
            'formKeptExpiry' => '-infinity',
            'formSuper' => 'on',
            ValueObjectRole::FORM_ID_NAME => 'auditor',
        ];

        self::assertEquals(new ValueObjectRole(name: '', canInheritRights: false), DTORole::createFromFormRequest());
    }

    /**
     * An empty name does not fall back to the posted one either, which may belong to another role.
     */
    #[TestWith(['auditor'])]
    #[TestWith([''])]
    public function testCreateFromFormRequestTakesTheGivenNameInPlaceOfThePostedOne(string $name): void
    {
        $_POST = [ValueObjectRole::FORM_ID_NAME => 'another role'];

        self::assertSame($name, DTORole::createFromFormRequest(name: $name)->Name);
    }

    public function testCreateMembershipsFromFormRequestTakesTheSelectedRoles(): void
    {
        // The options have encoded values, as a value can lose characters.
        $_POST = [
            'adminmembers' => ['carol'],
            'memberof' => ['100%25%0Aauditors'],
            'members' => ['alice', 'bob'],
        ];

        self::assertEquals(
            new Memberships(memberOf: ["100%\nauditors"], members: ['alice', 'bob'], adminMembers: ['carol']),
            DTORole::createMembershipsFromFormRequest(),
        );
    }

    public function testCreateMembershipsFromFormRequestTakesNothingFromTheQuery(): void
    {
        $_GET = ['adminmembers' => ['carol'], 'memberof' => ['auditors'], 'members' => ['alice']];

        self::assertEquals(new Memberships(), DTORole::createMembershipsFromFormRequest());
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
        $_GET = [];
        $_POST = [];
    }
}
