<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\DDD\ValueObjects\Role;
use PhpPgAdmin\Website\CreateRole;
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversMethod(CreateRole::class, 'buildCreateOrEditRoleTable')]
#[CoversMethod(CreateRole::class, 'handlePostRequest')]
final class CreateRoleTest extends TestCase
{
    private const CREATED_ROLE = 'ppa_test_created_role';

    /**
     * With characters that the value of an option can lose, and with an encoded character, which stays as it is.
     */
    private const GROUP_ROLE = "ppa_test_\x1B100%25\ngroup_of_the_created_role";
    private const MEMBER_ROLE = "ppa_test_\x1B100%25\nmember_of_the_created_role";
    private const ADMIN_MEMBER_ROLE = "ppa_test_\x1B100%25\nadmin_member_of_the_created_role";

    public function testACreateLeadsToTheRolesWithAMessage(): void
    {
        $role = TestEnvironment::perThread(self::CREATED_ROLE);
        $_POST = [Role::FORM_ID_NAME => $role];

        self::assertSame(
            ['roles.php', ['message' => 'Role created.', 'server' => RunningServer::id(), 'subject' => 'server']],
            PageRedirect::afterPost(CreateRole::class),
        );
        self::assertNotNull(RunningServer::connection()->getRole($role));
    }

    public function testACreateGivesTheRoleTheSelectedMemberships(): void
    {
        $role = TestEnvironment::perThread(self::CREATED_ROLE);
        $group = self::createRole(self::GROUP_ROLE);
        $member = self::createRole(self::MEMBER_ROLE);
        $adminMember = self::createRole(self::ADMIN_MEMBER_ROLE);
        $_POST = [
            'adminmembers' => [rawurlencode($adminMember)],
            'memberof' => [rawurlencode($group)],
            'members' => [rawurlencode($member)],
            Role::FORM_ID_NAME => $role,
        ];

        PageRedirect::afterPost(CreateRole::class);

        $connection = RunningServer::connection();
        self::assertSame([$group], $connection->getMemberOf($role));
        self::assertSame([$member], $connection->getMembers($role));
        self::assertSame([$adminMember], $connection->getMembers($role, onlyAdminMembers: true));
    }

    public function testACreateTakesNoMembershipsFromTheUrl(): void
    {
        $role = TestEnvironment::perThread(self::CREATED_ROLE);
        $_GET += [
            'adminmembers' => [rawurlencode(self::createRole(self::ADMIN_MEMBER_ROLE))],
            'memberof' => [rawurlencode(self::createRole(self::GROUP_ROLE))],
            'members' => [rawurlencode(self::createRole(self::MEMBER_ROLE))],
        ];
        // A browser posts nothing for a select in which nothing is selected.
        $_POST = [Role::FORM_ID_NAME => $role];

        self::assertNotNull(PageRedirect::afterPost(CreateRole::class));

        $connection = RunningServer::connection();
        self::assertSame([], $connection->getMemberOf($role));
        self::assertSame([], $connection->getMembers($role));
        self::assertSame([], $connection->getMembers($role, onlyAdminMembers: true));
    }

    public function testACreateWithAPasswordThatDoesNotMatchItsConfirmationCreatesNoRole(): void
    {
        $role = TestEnvironment::perThread(self::CREATED_ROLE);
        $_POST = [
            Role::FORM_ID_NAME => $role,
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered confirmation',
        ];

        self::assertNull(PageRedirect::afterPost(CreateRole::class));
        self::assertNull(RunningServer::connection()->getRole($role));
    }

    public function testAfterAFailedCreateThePageSaysSoAndShowsTheErrorOfPostgreSql(): void
    {
        // PostgreSQL cannot create a role whose name another role has.
        $role = self::createRole(self::CREATED_ROLE);
        $_POST = [Role::FORM_ID_NAME => $role];

        $body = PageBody::afterPost(CreateRole::class);
        $errors = PageBody::query($body, './/pre[@class="error"]');

        self::assertSame(['Create role failed.'], PageBody::messages($body));
        self::assertCount(1, $errors);
        // The error names the role in every language.
        self::assertStringContainsString($role, $errors[0]->textContent);
    }

    #[TestWith(['memberof[]'])]
    #[TestWith(['members[]'])]
    #[TestWith(['adminmembers[]'])]
    public function testTheFormOffersARoleWithAnExpiryDateThatPhpCannotParse(string $memberships): void
    {
        $role = self::createRole(self::MEMBER_ROLE);
        RunningServer::connection()->exec("ALTER ROLE \"{$role}\" VALID UNTIL '2031-12-31 04:05'");

        // PHP takes 31/12/2031 for a day in the 31st month.
        $body = RunningServer::withDateStyle('sql,dmy', static fn (): \DOMElement => PageBody::of(CreateRole::class));

        self::assertCount(1, PageBody::query(
            $body,
            './/select[@id="' . $memberships . '"]/option[@value="' . rawurlencode($role) . '"]',
        ));
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = ['server' => RunningServer::id()];
        $_POST = [];
        RunningServer::logIn();

        // Removes what an aborted run of this thread left behind.
        self::dropTheRoles();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::dropTheRoles();

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * @return string The name of the role in this thread.
     */
    private static function createRole(string $role): string
    {
        $role = TestEnvironment::perThread($role);
        RunningServer::connection()->exec("CREATE ROLE \"{$role}\"");

        return $role;
    }

    /**
     * Dropping a role revokes its memberships as well.
     */
    private static function dropTheRoles(): void
    {
        foreach ([self::CREATED_ROLE, self::GROUP_ROLE, self::MEMBER_ROLE, self::ADMIN_MEMBER_ROLE] as $role) {
            RunningServer::connection()->exec('DROP ROLE IF EXISTS "' . TestEnvironment::perThread($role) . '"');
        }
    }
}
