<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\DDD\ValueObjects\Role;
use PhpPgAdmin\Website\{AlterRole, CreateRole};
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect};

#[CoversMethod(AlterRole::class, 'buildHtmlBody')]
#[CoversMethod(AlterRole::class, 'handlePostRequest')]
#[CoversMethod(CreateRole::class, 'buildCreateOrEditRoleTable')]
#[CoversMethod(CreateRole::class, 'buildUrlAfterCancel')]
final class AlterRoleTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    public function testThePageHasTheTopBarAndATrailToTheServerAndTheRole(): void
    {
        $body = self::body();

        self::assertCount(1, PageBody::query($body, './/div[@class="topbar"]'));
        self::assertCount(1, PageBody::query($body, './/div[@class="trail"]//a[@title="Server"]'));

        $roleLabels = PageBody::query($body, './/div[@class="trail"]//a[@title="Role"]/span[@class="label"]');
        self::assertCount(1, $roleLabels);
        self::assertSame('auditor', $roleLabels[0]->textContent);
    }

    public function testTheHeadingLinksToTheHelpOnAlteringARole(): void
    {
        $h2 = PageBody::onlyElement(self::body(), 'h2');

        self::assertSame('Alter', $h2->firstChild?->textContent);
        self::assertSame(
            'help.php?help=pg.role.alter&server=127.0.0.1%3A5432%3Aallow',
            PageBody::onlyElement($h2, 'a')->getAttribute('href'),
        );
    }

    public function testTheFormIsPostedToTheUrlOfThePage(): void
    {
        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertFalse($form->hasAttribute('action'));
    }

    public function testTheHiddenFieldsOfTheFormAreTheActionAndTheServer(): void
    {
        self::assertSame(
            [['action', 'save_create'], ['server', self::SERVER_ID]],
            PageBody::hiddenFields(self::form()),
        );
    }

    public function testTheFormShowsNoNameAndNoPasswordsOfTheUrl(): void
    {
        $_GET += [
            Role::FORM_ID_NAME => 'from_the_url',
            Role::FORM_ID_PASSWORD => 'From the URL',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'From the URL',
        ];

        $form = self::form();

        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_NAME));
        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD));
        self::assertSame('', PageBody::fieldValue($form, Role::FORM_ID_PASSWORD_CONFIRMATION));
    }

    public function testCancelLeadsBackToTheRolesWithoutAMessage(): void
    {
        // With a changed connection limit and a new password, which get past the checks of an alter.
        $_POST = [
            'cancel' => 'Cancel',
            'formConnLimit' => '7',
            'server' => self::SERVER_ID,
            Role::FORM_ID_NAME => 'auditor',
            Role::FORM_ID_PASSWORD => 'Entered password',
            Role::FORM_ID_PASSWORD_CONFIRMATION => 'Entered password',
        ];

        self::assertSame(
            ['roles.php', ['server' => self::SERVER_ID, 'subject' => 'server']],
            PageRedirect::afterPost(AlterRole::class),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'rolename' => 'auditor',
            'server' => self::SERVER_ID,
        ];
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
        // Without a login, the page reads no role from the server, which these tests do not need.
        return PageBody::of(AlterRole::class);
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(self::body(), 'form');
    }
}
