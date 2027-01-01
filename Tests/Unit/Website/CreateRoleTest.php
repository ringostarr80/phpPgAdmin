<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\DDD\ValueObjects\Role;
use PhpPgAdmin\Website\CreateRole;
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect};

#[CoversMethod(CreateRole::class, 'buildHtmlBody')]
#[CoversMethod(CreateRole::class, 'buildCreateOrEditFormParagraphButtonsTable')]
#[CoversMethod(CreateRole::class, 'buildCreateOrEditRoleTable')]
#[CoversMethod(CreateRole::class, 'buildKeptExpiryLabel')]
#[CoversMethod(CreateRole::class, 'buildUrlAfterCancel')]
#[CoversMethod(CreateRole::class, 'handlePostRequest')]
final class CreateRoleTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    public function testThePageHasTheTopBarAndATrailToTheServer(): void
    {
        $body = self::body();

        self::assertCount(1, PageBody::query($body, './/div[@class="topbar"]'));
        self::assertCount(1, PageBody::query($body, './/div[@class="trail"]//a[@title="Server"]'));
    }

    public function testTheHeadingLinksToTheHelpOnCreatingARole(): void
    {
        $h2 = PageBody::onlyElement(self::body(), 'h2');

        self::assertSame('Create role', $h2->firstChild?->textContent);
        self::assertSame(
            'help.php?help=pg.role.create&server=127.0.0.1%3A5432%3Aallow',
            PageBody::onlyElement($h2, 'a')->getAttribute('href'),
        );
    }

    public function testTheFormIsPostedAndStartsWithoutANameAndWithoutAttributes(): void
    {
        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_NAME));
        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD));
        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD_CONFIRMATION));
        self::assertSame([], self::checkedCheckboxes($form));
    }

    public function testTheFormShowsNoValuesOfTheUrl(): void
    {
        $_GET += self::fieldsInTheUrl();

        $form = self::form();

        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_NAME));
        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD));
        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD_CONFIRMATION));
        self::assertSame([], self::checkedCheckboxes($form));
        self::assertSame('-1', PageBody::fieldValue($form, 'formConnLimit'));
        self::assertSame('', PageBody::fieldValue($form, 'formExpires'));
        self::assertSame([], PageBody::query($form, './/input[@name="formKeptExpiry"]'));
    }

    public function testTheNameOfTheRoleCanBeEntered(): void
    {
        self::assertFalse(PageBody::field(self::form(), Role::FORM_ID_NAME)->hasAttribute('readonly'));
    }

    public function testAfterAFailedCreateTheFormKeepsTheEnteredNameAndPasswords(): void
    {
        self::postTheForm();

        $form = self::form();

        self::assertSame('auditor', PageBody::fieldValue($form, Role::FORM_ID_NAME));
        self::assertSame('Entered password', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD));
        self::assertSame('Entered confirmation', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD_CONFIRMATION));
    }

    public function testAfterAFailedCreateTheNameCanStillBeChanged(): void
    {
        // A name that another role already has is a common reason for the create to fail.
        self::postTheForm();

        self::assertFalse(PageBody::field(self::form(), Role::FORM_ID_NAME)->hasAttribute('readonly'));
    }

    #[TestWith(['formSuper'])]
    #[TestWith(['formCreateDB'])]
    #[TestWith(['formCreateRole'])]
    #[TestWith(['formInherits'])]
    #[TestWith(['formCanLogin'])]
    public function testAfterAFailedCreateTheFormChecksOnlyTheCheckedAttribute(string $checkbox): void
    {
        // The browser posts a checked checkbox as "on" and leaves out an unchecked one.
        self::postTheForm([$checkbox => 'on']);

        self::assertSame([$checkbox], self::checkedCheckboxes(self::form()));
    }

    public function testAfterAFailedCreateTheFormKeepsTheEnteredConnectionLimitAndExpiry(): void
    {
        self::postTheForm(['formConnLimit' => '7', 'formExpires' => '2031-02-03T04:05']);

        $form = self::form();

        self::assertSame('7', PageBody::fieldValue($form, 'formConnLimit'));
        self::assertSame('2031-02-03T04:05', PageBody::fieldValue($form, 'formExpires'));
        self::assertSame([], PageBody::query($form, './/input[@name="formKeptExpiry"]'));
    }

    /**
     * Browsers take years after 9999 as well.
     */
    #[TestWith(['12000-01-02T03:04', ''])]
    #[TestWith(['', '12000-01-02T03:04'])]
    public function testAfterAFailedCreateTheFormKeepsAnExpiryThatTheFieldCannotShow(
        string $entered,
        string $kept,
    ): void {
        self::postTheForm(['formExpires' => $entered, 'formKeptExpiry' => $kept]);

        $form = self::form();

        self::assertSame('', PageBody::fieldValue($form, 'formExpires'));
        self::assertSame(
            ['12000-01-02T03:04'],
            array_map(
                static fn (\DOMElement $checkbox): string => $checkbox->getAttribute('value'),
                PageBody::query($form, './/input[@name="formKeptExpiry"][@checked]'),
            ),
        );
    }

    public function testAfterACreateWithoutANameThePageAsksForOne(): void
    {
        self::postTheForm([Role::FORM_ID_NAME => '']);

        self::assertSame(
            ['You must give a name for the role.'],
            PageBody::messages(PageBody::afterPost(CreateRole::class)),
        );
    }

    public function testANameInTheUrlDoesNotMakeUpForAMissingOne(): void
    {
        $_GET += self::fieldsInTheUrl();

        self::assertSame(
            ['You must give a name for the role.'],
            PageBody::messages(PageBody::afterPost(CreateRole::class)),
        );
    }

    public function testAPasswordWithoutAConfirmationDoesNotMatchIt(): void
    {
        $_POST = [
            Role::FORM_ID_NAME => 'auditor',
            Role::FORM_ID_PASSWORD => 'Entered password',
        ];

        self::assertSame(
            ['Password does not match confirmation.'],
            PageBody::messages(PageBody::afterPost(CreateRole::class)),
        );
    }

    public function testAConfirmationWithoutAPasswordDoesNotMatchIt(): void
    {
        $_POST = [
            Role::FORM_ID_NAME => 'auditor',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered confirmation',
        ];

        self::assertSame(
            ['Password does not match confirmation.'],
            PageBody::messages(PageBody::afterPost(CreateRole::class)),
        );
    }

    #[TestWith(['auditor'])]
    #[TestWith([''])]
    public function testCancelLeadsBackToTheRolesWithoutAMessageWhetherOrNotTheFormIsFilledIn(string $name): void
    {
        $_POST = [
            'cancel' => 'Cancel',
            'server' => self::SERVER_ID,
            Role::FORM_ID_NAME => $name,
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered password',
        ];

        self::assertSame(
            ['roles.php', ['server' => self::SERVER_ID, 'subject' => 'server']],
            PageRedirect::afterPost(CreateRole::class),
        );
    }

    public function testACancelInTheUrlDoesNotCancelACreate(): void
    {
        $_GET['cancel'] = 'Cancel';
        self::postTheForm([Role::FORM_ID_NAME => '']);

        self::assertNull(PageRedirect::afterPost(CreateRole::class));
        self::assertSame(
            ['You must give a name for the role.'],
            PageBody::messages(PageBody::afterPost(CreateRole::class)),
        );
    }

    public function testTheHiddenFieldsOfTheFormAreTheActionAndTheServer(): void
    {
        self::assertSame(
            [['action', 'save_create'], ['server', self::SERVER_ID]],
            PageBody::hiddenFields(self::form()),
        );
    }

    public function testTheButtonsCreateOrCancel(): void
    {
        $buttons = PageBody::onlyElement(self::form(), 'p');

        self::assertSame(
            '<p><input type="hidden" name="action" value="save_create">'
                . '<input type="hidden" name="server" value="' . self::SERVER_ID . '">'
                . '<input type="submit" name="create" value="Create">&nbsp;'
                . '<input type="submit" name="cancel" value="Cancel" formnovalidate="formnovalidate"></p>',
            $buttons->ownerDocument?->saveHTML($buttons),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = ['server' => self::SERVER_ID];
        $_POST = [];
        $_SESSION = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    private static function body(): \DOMElement
    {
        // Without a login, the form has no roles to choose for the memberships, which these tests do not check.
        return PageBody::of(CreateRole::class);
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(self::body(), 'form');
    }

    /**
     * The fields of the form, as a link can have them in its URL.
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
            Role::FORM_ID_NAME => 'from_the_url',
            Role::FORM_ID_PASSWORD => 'From the URL',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'From the URL',
        ];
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

    /**
     * The request after a failed create: the constructor redirects to the roles after a successful one, so the page
     * only shows a posted form when the create failed. The passwords do not match, which fails a create.
     *
     * @param array<string, string> $fields The posted fields besides the name and the passwords.
     */
    private static function postTheForm(array $fields = []): void
    {
        $_POST = [
            Role::FORM_ID_NAME => 'auditor',
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered confirmation',
            ...$fields,
        ];
    }
}
