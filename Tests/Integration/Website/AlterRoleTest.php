<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\DDD\ValueObjects\Role;
use PhpPgAdmin\Website\{AlterRole, CreateRole};
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{NameZero, PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversMethod(AlterRole::class, 'buildHtmlBody')]
#[CoversMethod(AlterRole::class, 'handlePostRequest')]
#[CoversMethod(CreateRole::class, 'buildCreateOrEditRoleTable')]
#[CoversMethod(CreateRole::class, 'buildKeptExpiryLabel')]
final class AlterRoleTest extends TestCase
{
    private const ALTERED_ROLE = 'ppa_test_altered_role';

    /**
     * Without them, it has the name of the altered role.
     */
    private const ROLE_WITH_CONTROL_CHARACTERS = "\x1B" . self::ALTERED_ROLE;

    /**
     * With characters that the value of an option can lose, and with an encoded character, which stays as it is.
     */
    private const GROUP_ROLE = "ppa_test_\x1B100%25\ngroup_role";
    private const MEMBER_ROLE = "ppa_test_\x1B100%25\nmember_role";
    private const ADMIN_MEMBER_ROLE = "ppa_test_\x1B100%25\nadmin_member_role";

    private const MISSING_ROLE = 'ppa_test_missing_role';

    /**
     * The attributes of a role that the form shows as checkboxes.
     */
    private const ATTRIBUTES = ['SUPERUSER', 'CREATEDB', 'CREATEROLE', 'INHERIT', 'LOGIN'];

    private ?NameZero $nameZero = null;

    public function testTheFormShowsTheNameOfTheRoleWithoutLettingItBeChanged(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);

        $name = PageBody::field(self::form(), Role::FORM_ID_NAME);

        self::assertSame($role, $name->getAttribute('value'));
        self::assertTrue($name->hasAttribute('readonly'));
        // PostgreSQL keeps no more than 63 bytes of a name.
        self::assertSame('63', $name->getAttribute('maxlength'));
    }

    public function testTheFormShowsTheNameZero(): void
    {
        // PHP's empty() takes "0" for an empty string, PostgreSQL takes it as a name.
        $this->nameZero = NameZero::take();
        $this->nameZero->createRole();
        $_GET['rolename'] = NameZero::NAME;

        self::assertSame(NameZero::NAME, PageBody::fieldValue(self::form(), Role::FORM_ID_NAME));
    }

    #[TestWith(['SUPERUSER', 'formSuper'])]
    #[TestWith(['CREATEDB', 'formCreateDB'])]
    #[TestWith(['CREATEROLE', 'formCreateRole'])]
    #[TestWith(['INHERIT', 'formInherits'])]
    #[TestWith(['LOGIN', 'formCanLogin'])]
    public function testTheFormChecksOnlyTheAttributeThatTheRoleHas(string $attribute, string $checkbox): void
    {
        $options = array_map(
            static fn (string $other): string => $other === $attribute ? $other : "NO{$other}",
            self::ATTRIBUTES,
        );
        self::createRole(self::ALTERED_ROLE, implode(' ', $options));

        self::assertSame([$checkbox], self::checkedCheckboxes(self::form()));
    }

    public function testTheFormShowsTheConnectionLimitAndTheExpiryOfTheRole(): void
    {
        // PostgreSQL gives the time back in the time zone of the session, in which it takes it.
        self::createRole(self::ALTERED_ROLE, "CONNECTION LIMIT 7 VALID UNTIL '2031-02-03 04:05'");

        $form = self::form();

        self::assertSame('7', PageBody::fieldValue($form, 'formConnLimit'));
        self::assertSame('2031-02-03T04:05', PageBody::fieldValue($form, 'formExpires'));
        self::assertSame([], self::keptExpiryLabels($form));
    }

    public function testTheFormShowsAnExpiryThatTheFieldCannotShowAsACheckedCheckboxNextToIt(): void
    {
        self::createRole(self::ALTERED_ROLE, "VALID UNTIL '-infinity'");

        $form = self::form();

        self::assertSame('', PageBody::fieldValue($form, 'formExpires'));
        $labels = PageBody::query($form, './/td[input[@id="formExpires"]]/label');
        self::assertCount(1, $labels);
        self::assertSame('-infinity', $labels[0]->textContent);
        $checkbox = PageBody::onlyElement($labels[0], 'input');
        self::assertSame('checkbox', $checkbox->getAttribute('type'));
        self::assertSame('formKeptExpiry', $checkbox->getAttribute('name'));
        self::assertSame('-infinity', $checkbox->getAttribute('value'));
        self::assertTrue($checkbox->hasAttribute('checked'));
    }

    public function testTheFormSelectsTheMembershipsOfTheRole(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        $group = self::createRole(self::GROUP_ROLE);
        $member = self::createRole(self::MEMBER_ROLE);
        $adminMember = self::createRole(self::ADMIN_MEMBER_ROLE);
        $connection = RunningServer::connection();
        $connection->exec("GRANT \"{$group}\" TO \"{$role}\"");
        $connection->exec("GRANT \"{$role}\" TO \"{$member}\"");
        $connection->exec("GRANT \"{$role}\" TO \"{$adminMember}\" WITH ADMIN OPTION");

        $form = self::form();

        self::assertSame([rawurlencode($group)], PageBody::selectedValues($form, 'memberof[]'));
        self::assertSame([rawurlencode($member)], PageBody::selectedValues($form, 'members[]'));
        self::assertSame([rawurlencode($adminMember)], PageBody::selectedValues($form, 'adminmembers[]'));
    }

    public function testForARoleThatDoesNotExistTheFormShowsNoAttributesAndNoMemberships(): void
    {
        $_GET['rolename'] = self::MISSING_ROLE;

        $form = self::form();

        self::assertSame([], self::checkedCheckboxes($form));
        self::assertSame('', PageBody::fieldValue($form, 'formConnLimit'));
        self::assertSame('', PageBody::fieldValue($form, 'formExpires'));
        self::assertSame([], self::keptExpiryLabels($form));

        foreach (['memberof[]', 'members[]', 'adminmembers[]'] as $memberships) {
            self::assertSame([], PageBody::selectedValues($form, $memberships));
        }
    }

    public function testAfterAFailedAlterTheFormKeepsTheEnteredPasswords(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        // The alter fails, as the password does not match its confirmation.
        $_POST = [
            Role::FORM_ID_NAME => $role,
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered confirmation',
        ];

        $form = self::form();

        self::assertSame('Entered password', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD));
        self::assertSame('Entered confirmation', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD_CONFIRMATION));
    }

    public function testAfterAFailedAlterTheFormChecksOnlyTheCheckedAttributes(): void
    {
        $role = self::createRole(self::ALTERED_ROLE, 'SUPERUSER CREATEDB NOCREATEROLE INHERIT NOLOGIN');
        // A browser posts nothing for an unchecked checkbox.
        $_POST = [
            'formCanLogin' => 'on',
            'formCreateDB' => 'on',
            'formCreateRole' => 'on',
            Role::FORM_ID_NAME => $role,
        ];

        self::assertSame(['formCreateDB', 'formCreateRole', 'formCanLogin'], self::checkedCheckboxes(self::form()));
    }

    #[TestWith(['9', '2033-04-05T06:07'])]
    // No limit, and a password that never expires.
    #[TestWith(['-1', ''])]
    public function testAfterAFailedAlterTheFormKeepsTheEnteredConnectionLimitAndExpiry(
        string $connectionLimit,
        string $expiry,
    ): void {
        $role = self::createRole(self::ALTERED_ROLE, "CONNECTION LIMIT 7 VALID UNTIL '2031-02-03 04:05'");
        $_POST = [
            'formConnLimit' => $connectionLimit,
            'formExpires' => $expiry,
            Role::FORM_ID_NAME => $role,
        ];

        $form = self::form();

        self::assertSame($connectionLimit, PageBody::fieldValue($form, 'formConnLimit'));
        self::assertSame($expiry, PageBody::fieldValue($form, 'formExpires'));
    }

    /**
     * @param string $entered What was entered in the field, which cannot show the stored expiry.
     */
    #[TestWith(['', true])]
    #[TestWith(['', false])]
    #[TestWith(['2031-02-03T04:05', true])]
    #[TestWith(['2031-02-03T04:05', false])]
    public function testAfterAFailedAlterTheCheckboxOfAnExpiryThatTheFieldCannotShowStaysAsItWas(
        string $entered,
        bool $isChecked,
    ): void {
        $role = self::createRole(self::ALTERED_ROLE, "VALID UNTIL '-infinity'");
        $_POST = [
            'formExpires' => $entered,
            Role::FORM_ID_NAME => $role,
            ...($isChecked ? ['formKeptExpiry' => '-infinity'] : []),
        ];

        $form = self::form();

        self::assertSame($entered, PageBody::fieldValue($form, 'formExpires'));
        $labels = self::keptExpiryLabels($form);
        self::assertCount(1, $labels);
        self::assertSame('-infinity', $labels[0]->textContent);
        $checkbox = PageBody::onlyElement($labels[0], 'input');
        self::assertSame('-infinity', $checkbox->getAttribute('value'));
        self::assertSame($isChecked, $checkbox->hasAttribute('checked'));
    }

    /**
     * An attempt with a year after 9999 left a checked checkbox for that expiry in the form.
     */
    public function testAfterAFailedAlterTheCheckboxOfAnotherExpiryDoesNotCheckTheOneOfTheStoredExpiry(): void
    {
        $role = self::createRole(self::ALTERED_ROLE, "VALID UNTIL '-infinity'");
        $_POST = [
            'formExpires' => '2032-01-01T00:00',
            'formKeptExpiry' => '20000-01-01T00:00',
            Role::FORM_ID_NAME => $role,
        ];

        $labels = self::keptExpiryLabels(self::form());

        self::assertCount(1, $labels);
        $checkbox = PageBody::onlyElement($labels[0], 'input');
        self::assertSame('-infinity', $checkbox->getAttribute('value'));
        self::assertFalse($checkbox->hasAttribute('checked'));
    }

    public function testAfterAFailedAlterOfARoleThatIsGoneTheFormKeepsWhatWasEntered(): void
    {
        $_GET['rolename'] = self::MISSING_ROLE;
        $_POST = ['formCanLogin' => 'on', 'formConnLimit' => '9', Role::FORM_ID_NAME => self::MISSING_ROLE];

        $form = self::form();

        self::assertSame(self::MISSING_ROLE, PageBody::fieldValue($form, Role::FORM_ID_NAME));
        self::assertSame(['formCanLogin'], self::checkedCheckboxes($form));
        self::assertSame('9', PageBody::fieldValue($form, 'formConnLimit'));
        self::assertCount(1, PageBody::query($form, './/input[@type="submit"][@name="alter"]'));
    }

    public function testAfterAFailedAlterTheFormShowsTheNameOfTheUrlAndNotThePostedOne(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        // The field only shows the name, so another one does not rename the role.
        $_POST = [Role::FORM_ID_NAME => 'ppa_test_posted_name'];

        self::assertSame($role, PageBody::fieldValue(self::form(), Role::FORM_ID_NAME));
    }

    public function testAfterAFailedAlterTheFormKeepsTheSelectedMemberships(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        $group = self::createRole(self::GROUP_ROLE);
        $member = self::createRole(self::MEMBER_ROLE);
        $adminMember = self::createRole(self::ADMIN_MEMBER_ROLE);
        $_POST = [
            'adminmembers' => [rawurlencode($adminMember)],
            'memberof' => [rawurlencode($group)],
            'members' => [rawurlencode($member)],
            Role::FORM_ID_NAME => $role,
        ];

        $form = self::form();

        self::assertSame([rawurlencode($group)], PageBody::selectedValues($form, 'memberof[]'));
        self::assertSame([rawurlencode($member)], PageBody::selectedValues($form, 'members[]'));
        self::assertSame([rawurlencode($adminMember)], PageBody::selectedValues($form, 'adminmembers[]'));
    }

    public function testAfterAFailedAlterTheFormLeavesDeselectedMembershipsDeselected(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        $group = self::createRole(self::GROUP_ROLE);
        $member = self::createRole(self::MEMBER_ROLE);
        $adminMember = self::createRole(self::ADMIN_MEMBER_ROLE);
        $connection = RunningServer::connection();
        $connection->exec("GRANT \"{$group}\" TO \"{$role}\"");
        $connection->exec("GRANT \"{$role}\" TO \"{$member}\"");
        $connection->exec("GRANT \"{$role}\" TO \"{$adminMember}\" WITH ADMIN OPTION");
        // A browser posts nothing for a select in which nothing is selected.
        $_POST = [Role::FORM_ID_NAME => $role];

        $form = self::form();

        self::assertSame([], PageBody::selectedValues($form, 'memberof[]'));
        self::assertSame([], PageBody::selectedValues($form, 'members[]'));
        self::assertSame([], PageBody::selectedValues($form, 'adminmembers[]'));
    }

    public function testAfterAnAlterWithAPasswordThatDoesNotMatchItsConfirmationThePageSaysSo(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        $_POST = [
            Role::FORM_ID_NAME => $role,
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered confirmation',
        ];

        self::assertSame(
            ['Password does not match confirmation.'],
            PageBody::messages(PageBody::afterPost(AlterRole::class)),
        );
    }

    public function testAnAlterWithAPasswordThatDoesNotMatchItsConfirmationLeavesTheRoleAsItIs(): void
    {
        $role = self::createRole(self::ALTERED_ROLE, 'CONNECTION LIMIT 3');
        $_POST = [
            'formConnLimit' => '7',
            Role::FORM_ID_NAME => $role,
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered confirmation',
        ];

        self::assertNull(PageRedirect::afterPost(AlterRole::class));
        self::assertSame(3, RunningServer::connection()->getRole($role)?->ConnectionLimit);
    }

    public function testAfterAFailedAlterThePageSaysItFailed(): void
    {
        // PostgreSQL cannot alter a role that does not exist.
        $_GET['rolename'] = self::MISSING_ROLE;
        $_POST = [Role::FORM_ID_NAME => self::MISSING_ROLE];

        self::assertSame(['Role alter failed.'], PageBody::messages(PageBody::afterPost(AlterRole::class)));
    }

    public function testAfterAFailedAlterThePageStillShowsTheErrorOfPostgreSql(): void
    {
        $_GET['rolename'] = self::MISSING_ROLE;
        $_POST = [Role::FORM_ID_NAME => self::MISSING_ROLE];

        $errors = PageBody::query(PageBody::afterPost(AlterRole::class), './/pre[@class="error"]');

        self::assertCount(1, $errors);
        // The error names the role in every language.
        self::assertStringContainsString(self::MISSING_ROLE, $errors[0]->textContent);
    }

    public function testAnAlterWithAPasswordThatMatchesItsConfirmationLeadsToTheRolesWithAMessage(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        $_POST = [
            Role::FORM_ID_NAME => $role,
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered password',
        ];

        self::assertSame(
            ['roles.php', ['message' => 'Role altered.', 'server' => RunningServer::id(), 'subject' => 'server']],
            PageRedirect::afterPost(AlterRole::class),
        );
    }

    public function testAnAlterChangesTheRoleThatThePageShowedAndNotOneWithoutItsControlCharacters(): void
    {
        $otherRole = self::createRole(self::ALTERED_ROLE, 'CONNECTION LIMIT 3');
        $role = self::createRole(self::ROLE_WITH_CONTROL_CHARACTERS, 'CONNECTION LIMIT 3');
        $_GET['rolename'] = $role;
        $_POST = [
            ...PageBody::postedHiddenFields(self::form()),
            'formConnLimit' => '7',
            // The browser posts the field with the name as well, in which the control characters can be missing.
            Role::FORM_ID_NAME => $otherRole,
        ];

        PageRedirect::afterPost(AlterRole::class);

        self::assertSame(7, RunningServer::connection()->getRole($role)?->ConnectionLimit);
        self::assertSame(3, RunningServer::connection()->getRole($otherRole)?->ConnectionLimit);
    }

    /**
     * PHP drops all the fields of a form that is larger than post_max_size, but keeps the parameters of the URL.
     */
    public function testAFormThatArrivesWithoutItsFieldsAltersNothingAndSaysSo(): void
    {
        $role = self::createRole(
            self::ALTERED_ROLE,
            implode(' ', self::ATTRIBUTES) . " CONNECTION LIMIT 7 VALID UNTIL '2031-02-03 04:05'",
        );
        $group = self::createRole(self::GROUP_ROLE);
        $member = self::createRole(self::MEMBER_ROLE);
        $connection = RunningServer::connection();
        $connection->exec("GRANT \"{$group}\" TO \"{$role}\"");
        $connection->exec("GRANT \"{$role}\" TO \"{$member}\"");
        $unaltered = $connection->getRole($role);
        // The name of the field in the URL does not make up for the missing fields.
        $_GET[Role::FORM_ID_NAME] = $role;

        self::assertNull(PageRedirect::afterPost(AlterRole::class));
        $body = PageBody::afterPost(AlterRole::class);
        self::assertSame(
            [
                'Role alter failed. - The fields of the form did not arrive.'
                    . ' The form may be larger than PHP accepts (post_max_size).',
            ],
            PageBody::messages($body),
        );

        self::assertNotNull($unaltered);
        self::assertEquals($unaltered, $connection->getRole($role));
        self::assertSame([$group], $connection->getMemberOf($role));
        self::assertSame([$member], $connection->getMembers($role));

        // Nothing is known of what was entered, so an empty form would look like a role without attributes.
        $form = PageBody::onlyElement($body, 'form');
        self::assertCount(count(self::ATTRIBUTES), self::checkedCheckboxes($form));
        self::assertSame('7', PageBody::fieldValue($form, 'formConnLimit'));
        self::assertSame('2031-02-03T04:05', PageBody::fieldValue($form, 'formExpires'));
        self::assertSame([rawurlencode($group)], PageBody::selectedValues($form, 'memberof[]'));
        self::assertSame([rawurlencode($member)], PageBody::selectedValues($form, 'members[]'));
    }

    /**
     * @param string $shown What the field shows of the expiry, which the browser posts.
     * @param int $checkboxes How many checkboxes next to the field show the expiry instead.
     */
    #[TestWith(['2031-12-05 04:05', '2031-12-05T04:05', 0])]
    #[TestWith(['2031-12-31 23:59:59.123456', '2031-12-31T23:59', 0])]
    #[TestWith(['12000-01-02 03:04', '', 1])]
    #[TestWith(['0044-03-15 BC', '', 1])]
    #[TestWith(['-infinity', '', 1])]
    public function testAnAlterKeepsTheExpiryThatWasNotEditedWhateverTheDateStyle(
        string $expiry,
        string $shown,
        int $checkboxes,
    ): void {
        $role = self::createRole(self::ALTERED_ROLE, "VALID UNTIL '{$expiry}'");
        $unaltered = RunningServer::connection()->getRole($role);

        $form = RunningServer::withDateStyle('sql,dmy', self::form(...));
        self::assertSame($shown, PageBody::fieldValue($form, 'formExpires'));
        $labels = self::keptExpiryLabels($form);
        self::assertCount($checkboxes, $labels);
        $_POST = ['formConnLimit' => '7', 'formExpires' => $shown, Role::FORM_ID_NAME => $role];

        foreach ($labels as $label) {
            $_POST['formKeptExpiry'] = PageBody::onlyElement($label, 'input')->getAttribute('value');
        }

        RunningServer::withDateStyle('sql,dmy', static fn (): ?array => PageRedirect::afterPost(AlterRole::class));

        $altered = RunningServer::connection()->getRole($role);
        self::assertSame(7, $altered?->ConnectionLimit);
        self::assertNotNull($altered->Expires);
        self::assertEquals($unaltered?->Expires, $altered->Expires);
    }

    #[TestWith([''])]
    #[TestWith(['-infinity'])]
    public function testAnAlterGivesTheRoleTheEnteredExpiry(string $keptExpiry): void
    {
        $role = self::createRole(self::ALTERED_ROLE, "VALID UNTIL '-infinity'");
        $_POST = [
            'formExpires' => '2032-02-03T04:05',
            'formKeptExpiry' => $keptExpiry,
            Role::FORM_ID_NAME => $role,
        ];

        PageRedirect::afterPost(AlterRole::class);

        self::assertStringStartsWith(
            '2032-02-03T04:05:00',
            (string)RunningServer::connection()->getRole($role)?->Expires,
        );
    }

    public function testAnAlterWithTheExpiryUncheckedLetsThePasswordNeverExpire(): void
    {
        $role = self::createRole(self::ALTERED_ROLE, "VALID UNTIL '-infinity'");
        // A browser posts nothing for an unchecked checkbox.
        $_POST = ['formExpires' => '', Role::FORM_ID_NAME => $role];

        PageRedirect::afterPost(AlterRole::class);

        $altered = RunningServer::connection()->getRole($role);
        self::assertNotNull($altered);
        self::assertNull($altered->Expires);
    }

    public function testAnAlterWithAnExpiryThatIsNoDateFailsAndKeepsTheStoredOne(): void
    {
        $role = self::createRole(self::ALTERED_ROLE, "VALID UNTIL '-infinity'");
        $_POST = ['formExpires' => 'tomorrow at noon', Role::FORM_ID_NAME => $role];

        self::assertSame(['Role alter failed.'], PageBody::messages(PageBody::afterPost(AlterRole::class)));
        self::assertSame('-infinity', (string)RunningServer::connection()->getRole($role)?->Expires);
    }

    public function testAnAlterGivesTheRoleTheSelectedMemberships(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        $group = self::createRole(self::GROUP_ROLE);
        $member = self::createRole(self::MEMBER_ROLE);
        $adminMember = self::createRole(self::ADMIN_MEMBER_ROLE);
        $_POST = [
            'adminmembers' => [rawurlencode($adminMember)],
            'memberof' => [rawurlencode($group)],
            'members' => [rawurlencode($member)],
            Role::FORM_ID_NAME => $role,
        ];

        PageRedirect::afterPost(AlterRole::class);

        $connection = RunningServer::connection();
        self::assertSame([$group], $connection->getMemberOf($role));
        self::assertSame([$member], $connection->getMembers($role));
        self::assertSame([$adminMember], $connection->getMembers($role, onlyAdminMembers: true));
    }

    public function testAnAlterTakesNoAttributesAndNoPasswordFromTheUrl(): void
    {
        $role = self::createRole(self::ALTERED_ROLE, 'NOINHERIT');
        $unaltered = RunningServer::connection()->getRole($role);
        $_GET += self::fieldsInTheUrl();
        // A browser posts nothing for an unchecked checkbox.
        $_POST = [Role::FORM_ID_NAME => $role];

        self::assertNotNull(PageRedirect::afterPost(AlterRole::class));

        self::assertNotNull($unaltered);
        self::assertEquals($unaltered, RunningServer::connection()->getRole($role));
        self::assertNull(self::secretOf($role));
    }

    public function testAnAlterWithoutSelectedMembershipsTakesNoneFromTheUrl(): void
    {
        $role = self::createRole(self::ALTERED_ROLE);
        $group = self::createRole(self::GROUP_ROLE);
        $member = self::createRole(self::MEMBER_ROLE);
        $adminMember = self::createRole(self::ADMIN_MEMBER_ROLE);
        $connection = RunningServer::connection();
        $connection->exec("GRANT \"{$group}\" TO \"{$role}\"");
        $connection->exec("GRANT \"{$role}\" TO \"{$member}\"");
        $connection->exec("GRANT \"{$role}\" TO \"{$adminMember}\" WITH ADMIN OPTION");
        $_GET += [
            'adminmembers' => [rawurlencode($adminMember)],
            'memberof' => [rawurlencode($group)],
            'members' => [rawurlencode($member)],
        ];
        // A browser posts nothing for a select in which nothing is selected.
        $_POST = [Role::FORM_ID_NAME => $role];

        self::assertNotNull(PageRedirect::afterPost(AlterRole::class));

        self::assertSame([], $connection->getMemberOf($role));
        // An admin member that is not selected any more loses only the admin option and stays a member.
        self::assertSame([$adminMember], $connection->getMembers($role));
        self::assertSame([], $connection->getMembers($role, onlyAdminMembers: true));
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'rolename' => TestEnvironment::perThread(self::ALTERED_ROLE),
            'server' => RunningServer::id(),
        ];
        $_POST = [];
        RunningServer::logIn();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Dropping a role revokes its memberships as well.
        $roles = [
            self::ALTERED_ROLE,
            self::ROLE_WITH_CONTROL_CHARACTERS,
            self::GROUP_ROLE,
            self::MEMBER_ROLE,
            self::ADMIN_MEMBER_ROLE,
        ];

        foreach ($roles as $role) {
            RunningServer::connection()->exec('DROP ROLE IF EXISTS "' . TestEnvironment::perThread($role) . '"');
        }

        $this->nameZero?->release();

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * @return string The name of the role in this thread.
     */
    private static function createRole(string $role, string $options = ''): string
    {
        $connection = RunningServer::connection();
        $role = TestEnvironment::perThread($role);

        // Removes what an aborted run of this thread left behind.
        $connection->exec("DROP ROLE IF EXISTS \"{$role}\"");
        $connection->exec("CREATE ROLE \"{$role}\" {$options}");

        return $role;
    }

    /**
     * PageBody::of() leaves out the constructor, so a posted form does not alter the role.
     */
    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(PageBody::of(AlterRole::class), 'form');
    }

    /**
     * The fields of the form besides the memberships, as a link can have them in its URL.
     *
     * @return array<string, string>
     */
    private static function fieldsInTheUrl(): array
    {
        return [
            'formCanLogin' => 'on',
            'formConnLimit' => '7',
            'formCreateDB' => 'on',
            'formCreateRole' => 'on',
            'formExpires' => '2031-02-03T04:05',
            'formInherits' => 'on',
            'formKeptExpiry' => '-infinity',
            'formSuper' => 'on',
            Role::FORM_ID_NAME => 'ppa_test_role_from_the_url',
            Role::FORM_ID_PASSWORD => 'From the URL',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'From the URL',
        ];
    }

    /**
     * Read as the user of the tests, as only a superuser may read pg_authid.
     */
    private static function secretOf(string $role): mixed
    {
        $connection = RunningServer::connection();
        $statement = $connection->query(
            'SELECT rolpassword FROM pg_catalog.pg_authid WHERE rolname = ' . $connection->quote($role),
        );
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    /**
     * The labels with a checkbox for an expiry that the field cannot show.
     *
     * @return list<\DOMElement>
     */
    private static function keptExpiryLabels(\DOMElement $form): array
    {
        return PageBody::query($form, './/label[input[@name="formKeptExpiry"]]');
    }

    /**
     * The ids of the checked checkboxes of the form, in their order.
     *
     * @return list<string>
     */
    private static function checkedCheckboxes(\DOMElement $form): array
    {
        return array_map(
            static fn (\DOMElement $checkbox): string => $checkbox->getAttribute('id'),
            PageBody::query($form, './/input[@type="checkbox"][@checked]'),
        );
    }
}
