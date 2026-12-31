<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Tablespace;
use PhpPgAdmin\Website\CreateTablespace;
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect};

#[CoversMethod(CreateTablespace::class, 'buildCreateOrEditFormParagraphButtonsTable')]
#[CoversMethod(CreateTablespace::class, 'buildCreateOrEditTablespaceTable')]
#[CoversMethod(CreateTablespace::class, 'buildHtmlBody')]
#[CoversMethod(CreateTablespace::class, 'buildUrlAfterCancel')]
#[CoversMethod(CreateTablespace::class, 'handlePostRequest')]
final class CreateTablespaceTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    /**
     * @var array<mixed>
     */
    private array $server = [];

    public function testThePageHasTheTopBarAndATrailToTheServer(): void
    {
        $body = self::body();

        self::assertCount(1, PageBody::query($body, './/div[@class="topbar"]'));
        self::assertCount(1, PageBody::query($body, './/div[@class="trail"]//a[@title="Server"]'));
    }

    public function testTheHeadingLinksToTheHelpOnCreatingATablespace(): void
    {
        $h2 = PageBody::onlyElement(self::body(), 'h2');

        self::assertSame('Create tablespace', $h2->firstChild?->textContent);
        self::assertSame(
            'help.php?help=pg.tablespace.create&server=127.0.0.1%3A5432%3Aallow',
            PageBody::onlyElement($h2, 'a')->getAttribute('href'),
        );
    }

    public function testTheFormIsPostedAndStartsEmpty(): void
    {
        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertSame('', PageBody::fieldValue($form, Tablespace::FORM_ID_NAME));
        self::assertSame('', PageBody::fieldValue($form, Tablespace::FORM_ID_LOCATION));
        self::assertSame('', PageBody::fieldValue($form, Tablespace::FORM_ID_COMMENT));
    }

    public function testTheFormShowsNoValuesOfTheUrl(): void
    {
        $_GET += self::fieldsInTheUrl();

        $form = self::form();

        self::assertSame('', PageBody::fieldValue($form, Tablespace::FORM_ID_NAME));
        self::assertSame('', PageBody::fieldValue($form, Tablespace::FORM_ID_LOCATION));
        self::assertSame('', PageBody::fieldValue($form, Tablespace::FORM_ID_COMMENT));
    }

    public function testEachRowOfTheFormLabelsItsFieldAndMarksTheRequiredOnes(): void
    {
        $rows = array_map(
            static fn (\DOMElement $row): array => [
                PageBody::onlyElement($row, 'th')->getAttribute('class'),
                PageBody::onlyElement($row, 'label')->textContent,
                PageBody::onlyElement($row, 'label')->getAttribute('for'),
                PageBody::query($row, './td/*')[0]->getAttribute('id'),
            ],
            PageBody::query(self::form(), './table/tbody/tr'),
        );

        self::assertSame(
            [
                ['data left required', 'Name', Tablespace::FORM_ID_NAME, Tablespace::FORM_ID_NAME],
                ['data left required', 'Owner', Tablespace::FORM_ID_OWNER, Tablespace::FORM_ID_OWNER],
                ['data left required', 'Location', Tablespace::FORM_ID_LOCATION, Tablespace::FORM_ID_LOCATION],
                ['data left', 'Comment', Tablespace::FORM_ID_COMMENT, Tablespace::FORM_ID_COMMENT],
            ],
            $rows,
        );
    }

    public function testTheFieldsOfTheFormTakeTheWholeWidthOfTheirColumn(): void
    {
        // The default theme stretches the fields of a form table.
        self::assertSame('form-table', PageBody::onlyElement(self::form(), 'table')->getAttribute('class'));
    }

    public function testTheNameFieldTakesNoLongerNameThanPostgreSql(): void
    {
        self::assertSame(
            (string)PhpPgAdminConnection::MAX_NAME_LENGTH,
            PageBody::field(self::form(), Tablespace::FORM_ID_NAME)->getAttribute('maxlength'),
        );
    }

    public function testOnlyOneOwnerCanBeChosen(): void
    {
        // A tablespace has a single owner.
        self::assertFalse(PageBody::field(self::form(), Tablespace::FORM_ID_OWNER)->hasAttribute('multiple'));
    }

    public function testTheCommentFieldHasThreeLinesOf32Characters(): void
    {
        $commentField = PageBody::field(self::form(), Tablespace::FORM_ID_COMMENT);

        self::assertSame('32', $commentField->getAttribute('cols'));
        self::assertSame('3', $commentField->getAttribute('rows'));
    }

    public function testTheFormCreatesATablespaceInsteadOfAlteringOne(): void
    {
        $buttons = array_map(
            static fn (\DOMElement $input): array => [$input->getAttribute('name'), $input->getAttribute('value')],
            PageBody::query(self::form(), './/input[@type="submit"]'),
        );

        self::assertSame([['create', 'Create'], ['cancel', 'Cancel']], $buttons);
    }

    public function testAfterAFailedCreateTheFormShowsTheEnteredValues(): void
    {
        self::postTheForm();

        $form = self::form();

        self::assertSame('archive', PageBody::fieldValue($form, Tablespace::FORM_ID_NAME));
        self::assertSame('/srv/archive', PageBody::fieldValue($form, Tablespace::FORM_ID_LOCATION));
        self::assertSame('Old data', PageBody::fieldValue($form, Tablespace::FORM_ID_COMMENT));
    }

    public function testAfterAFailedCreateTheFormKeepsTheLineBreakTheCommentStartsWith(): void
    {
        // The browser posts a line break as a carriage return and a line feed.
        self::postTheForm(comment: "\r\nOld data");

        self::assertSame("\r\nOld data", PageBody::fieldValue(self::form(), Tablespace::FORM_ID_COMMENT));
    }

    public function testAfterAFailedCreateTheLocationCanStillBeChanged(): void
    {
        // A wrong location is a common reason for the create to fail.
        self::postTheForm();

        self::assertFalse(PageBody::field(self::form(), Tablespace::FORM_ID_LOCATION)->hasAttribute('readonly'));
    }

    public function testAfterACreateWithoutANameThePageAsksForOne(): void
    {
        // The browser only requires the field to be filled, so blanks get past it.
        self::postTheForm(name: ' ');

        self::assertSame(
            ['You must give a name for your tablespace.'],
            PageBody::messages(PageBody::afterPost(CreateTablespace::class)),
        );
    }

    public function testANameInTheUrlDoesNotMakeUpForAMissingOne(): void
    {
        $_GET += self::fieldsInTheUrl();

        self::assertSame(
            ['You must give a name for your tablespace.'],
            PageBody::messages(PageBody::afterPost(CreateTablespace::class)),
        );
    }

    public function testAfterACreateWithoutANameTheFormKeepsTheEnteredValues(): void
    {
        self::postTheForm(name: ' ');

        $form = PageBody::onlyElement(PageBody::afterPost(CreateTablespace::class), 'form');

        self::assertSame('/srv/archive', PageBody::fieldValue($form, Tablespace::FORM_ID_LOCATION));
        self::assertSame('Old data', PageBody::fieldValue($form, Tablespace::FORM_ID_COMMENT));
    }

    public function testACreateNamedZeroDoesNotAskForAName(): void
    {
        // PHP's empty() takes "0" for an empty string, PostgreSQL takes it as a name.
        self::postTheForm(name: '0');

        self::assertSame([], PageBody::messages(PageBody::afterPost(CreateTablespace::class)));
    }

    #[TestWith(['archive'])]
    #[TestWith([''])]
    public function testCancelLeadsBackToTheTablespacesWithoutAMessageWhetherOrNotTheFormIsFilledIn(string $name): void
    {
        $_POST = [
            'cancel' => 'Cancel',
            'server' => self::SERVER_ID,
            Tablespace::FORM_ID_COMMENT => 'Old data',
            Tablespace::FORM_ID_LOCATION => '/srv/archive',
            Tablespace::FORM_ID_NAME => $name,
        ];

        self::assertSame(
            ['tablespaces.php', ['server' => self::SERVER_ID, 'subject' => 'server']],
            PageRedirect::afterPost(CreateTablespace::class),
        );
    }

    public function testACancelInTheUrlDoesNotCancelACreate(): void
    {
        $_GET['cancel'] = 'Cancel';
        self::postTheForm(name: '');

        self::assertNull(PageRedirect::afterPost(CreateTablespace::class));
        self::assertSame(
            ['You must give a name for your tablespace.'],
            PageBody::messages(PageBody::afterPost(CreateTablespace::class)),
        );
    }

    public function testTheHiddenFieldsOfTheFormAreTheActionAndTheServer(): void
    {
        self::assertSame(
            [['action', 'save_create'], ['server', self::SERVER_ID]],
            PageBody::hiddenFields(self::form()),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $_GET = ['server' => self::SERVER_ID];
        $_POST = [];
        $_SESSION = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    private static function body(): \DOMElement
    {
        // Without a login, the form has no owners to choose from, which these tests do not check.
        return PageBody::of(CreateTablespace::class);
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
            Tablespace::FORM_ID_COMMENT => 'From the URL',
            Tablespace::FORM_ID_LOCATION => '/srv/from_the_url',
            Tablespace::FORM_ID_NAME => 'from_the_url',
        ];
    }

    /**
     * The request after a failed create: the constructor redirects to the tablespaces after a successful one, so the
     * page only shows a posted form when the create failed.
     */
    private static function postTheForm(string $name = 'archive', string $comment = 'Old data'): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            Tablespace::FORM_ID_COMMENT => $comment,
            Tablespace::FORM_ID_LOCATION => '/srv/archive',
            Tablespace::FORM_ID_NAME => $name,
        ];
    }
}
