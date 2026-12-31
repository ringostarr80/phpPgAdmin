<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\Website\DropRole;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\PageBody;

#[CoversMethod(DropRole::class, 'buildHtmlBody')]
final class DropRoleTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    private const ROLE = 'auditor';

    public function testThePageHasTheTopBarAndATrailToTheServerAndTheRole(): void
    {
        $body = self::body();

        self::assertCount(1, PageBody::query($body, './/div[@class="topbar"]'));
        self::assertCount(1, PageBody::query($body, './/div[@class="trail"]//a[@title="Server"]'));

        $roleLabels = PageBody::query($body, './/div[@class="trail"]//a[@title="Role"]/span[@class="label"]');
        self::assertCount(1, $roleLabels);
        self::assertSame(self::ROLE, $roleLabels[0]->textContent);
    }

    public function testTheHeadingLinksToTheHelpOnDroppingARole(): void
    {
        $h2 = PageBody::onlyElement(self::body(), 'h2');

        self::assertSame('Drop role', $h2->firstChild?->textContent);
        self::assertSame(
            'help.php?help=pg.role.drop&server=127.0.0.1%3A5432%3Aallow',
            PageBody::onlyElement($h2, 'a')->getAttribute('href'),
        );
    }

    public function testTheFormAsksWhetherToDropTheRole(): void
    {
        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertSame(
            'Are you sure you want to drop the role "' . self::ROLE . '"?',
            PageBody::onlyElement($form, 'p')->textContent,
        );
    }

    public function testTheFormPostsToTheUrlOfThePageWhichTellsTheRole(): void
    {
        $form = self::form();

        self::assertFalse($form->hasAttribute('action'));
        self::assertSame([['server', self::SERVER_ID]], PageBody::hiddenFields($form));
    }

    public function testTheFormIsSentByTheDropButton(): void
    {
        $submits = PageBody::query(self::form(), './/input[@type="submit"]');

        self::assertCount(1, $submits);
        self::assertSame('action', $submits[0]->getAttribute('name'));
        self::assertSame('Drop', $submits[0]->getAttribute('value'));
    }

    public function testCancelIsAButtonNextToTheDropButton(): void
    {
        // Kept in a variable, as the link has no siblings any more once nothing refers to the form.
        $form = self::form();
        $cancel = PageBody::onlyElement($form, 'a');

        self::assertSame('Cancel', $cancel->textContent);
        self::assertSame('button', $cancel->getAttribute('class'));
        // A space that does not break keeps it apart from the Drop button.
        self::assertInstanceOf(\DOMEntityReference::class, $cancel->previousSibling);
        self::assertSame('nbsp', $cancel->previousSibling->nodeName);
    }

    public function testCancelLeadsBackToTheRoles(): void
    {
        self::assertSame(
            'roles.php?server=127.0.0.1%3A5432%3Aallow&subject=server',
            PageBody::onlyElement(self::form(), 'a')->getAttribute('href'),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'rolename' => self::ROLE,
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
        return PageBody::of(DropRole::class);
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(self::body(), 'form');
    }
}
