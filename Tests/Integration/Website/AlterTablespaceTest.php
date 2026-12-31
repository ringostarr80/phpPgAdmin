<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Tablespace;
use PhpPgAdmin\Website\{AlterTablespace, CreateTablespace};
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{OtherOwner, PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversMethod(AlterTablespace::class, 'buildHtmlBody')]
#[CoversMethod(AlterTablespace::class, 'handlePostRequest')]
#[CoversMethod(CreateTablespace::class, 'buildCreateOrEditFormParagraphButtonsTable')]
#[CoversMethod(CreateTablespace::class, 'buildCreateOrEditTablespaceTable')]
final class AlterTablespaceTest extends TestCase
{
    /**
     * Every database cluster has it, so most tests do not need to create a tablespace, which needs an empty directory
     * on the database server.
     */
    private const TABLESPACE = 'pg_default';

    private const MISSING_TABLESPACE = 'ppa_test_missing_tablespace';

    private ?OtherOwner $otherOwner = null;

    public function testTheFormShowsTheNameAndTheOwnerOfTheTablespace(): void
    {
        $form = self::form();

        self::assertSame(self::TABLESPACE, PageBody::fieldValue($form, Tablespace::FORM_ID_NAME));
        self::assertSame(
            [rawurlencode(self::bootstrapSuperuser())],
            PageBody::selectedValues($form, Tablespace::FORM_ID_OWNER),
        );
    }

    public function testTheFormShowsTheStoredValuesInPlaceOfThoseOfTheUrl(): void
    {
        // The form offers this owner, so it could select it.
        $this->otherOwner = OtherOwner::create();
        $_GET += [
            Tablespace::FORM_ID_COMMENT => 'From the URL',
            Tablespace::FORM_ID_NAME => 'from_the_url',
            Tablespace::FORM_ID_OWNER => rawurlencode(OtherOwner::name()),
        ];

        $form = self::form();

        self::assertSame(self::TABLESPACE, PageBody::fieldValue($form, Tablespace::FORM_ID_NAME));
        self::assertSame(
            [rawurlencode(self::bootstrapSuperuser())],
            PageBody::selectedValues($form, Tablespace::FORM_ID_OWNER),
        );
        self::assertSame(self::commentOf(self::TABLESPACE), PageBody::fieldValue($form, Tablespace::FORM_ID_COMMENT));
    }

    public function testTheFormShowsAnOwnerThatCannotLogIn(): void
    {
        $connection = RunningServer::connection();
        // Removes what an aborted run of this thread left behind.
        self::dropTheTablespaceOfAGroup($connection);
        // Like a group role, which cannot log in and still can own a tablespace.
        $connection->exec('CREATE ROLE "' . self::group() . '" NOLOGIN');
        // PostgreSQL puts an in-place tablespace into its data directory, so it needs no empty directory.
        $connection->exec('SET allow_in_place_tablespaces = true');
        $connection->exec(
            'CREATE TABLESPACE "' . self::tablespaceOfAGroup() . '" OWNER "' . self::group() . '" LOCATION \'\'',
        );
        $_GET['tablespace'] = self::tablespaceOfAGroup();

        try {
            self::assertSame(
                [rawurlencode(self::group())],
                PageBody::selectedValues(self::form(), Tablespace::FORM_ID_OWNER),
            );
        } finally {
            self::dropTheTablespaceOfAGroup($connection);
        }
    }

    public function testTheFormAltersTheTablespaceInsteadOfCreatingOne(): void
    {
        self::assertSame([['alter', 'Alter'], ['cancel', 'Cancel']], self::buttons(self::form()));
    }

    public function testAfterAFailedAlterTheFormKeepsTheEnteredNameOwnerAndComment(): void
    {
        $this->otherOwner = OtherOwner::create();
        self::postTheForm(name: 'ppa_test_renamed', owner: OtherOwner::name(), comment: 'Entered comment');

        $form = self::form();

        self::assertSame('ppa_test_renamed', PageBody::fieldValue($form, Tablespace::FORM_ID_NAME));
        self::assertSame(
            [rawurlencode(OtherOwner::name())],
            PageBody::selectedValues($form, Tablespace::FORM_ID_OWNER),
        );
        self::assertSame('Entered comment', PageBody::fieldValue($form, Tablespace::FORM_ID_COMMENT));
    }

    public function testAfterAFailedAlterTheFormKeepsWhatItHadWhenTheTablespaceIsGone(): void
    {
        // Like a tablespace that was renamed or dropped after the form was opened.
        $_GET['tablespace'] = self::MISSING_TABLESPACE;
        $this->otherOwner = OtherOwner::create();
        self::postTheForm(
            name: 'ppa_test_renamed',
            owner: OtherOwner::name(),
            location: '/srv/archive',
            comment: 'Entered comment',
        );

        $form = self::form();

        self::assertSame('ppa_test_renamed', PageBody::fieldValue($form, Tablespace::FORM_ID_NAME));
        self::assertSame(
            [rawurlencode(OtherOwner::name())],
            PageBody::selectedValues($form, Tablespace::FORM_ID_OWNER),
        );
        self::assertSame('/srv/archive', PageBody::fieldValue($form, Tablespace::FORM_ID_LOCATION));
        self::assertSame('Entered comment', PageBody::fieldValue($form, Tablespace::FORM_ID_COMMENT));
        // The next post alters too, so its button must not offer to create.
        self::assertSame([['alter', 'Alter'], ['cancel', 'Cancel']], self::buttons($form));
    }

    public function testAfterAFailedAlterTheFormStillSelectsAnOwnerThatIsGone(): void
    {
        // Like a role that was dropped after the form was opened.
        self::postTheForm(owner: 'ppa_test_R&D_missing_role');

        $form = self::form();

        self::assertSame(
            [rawurlencode('ppa_test_R&D_missing_role')],
            PageBody::selectedValues($form, Tablespace::FORM_ID_OWNER),
        );
        // The owner of the tablespace stays among the choices.
        self::assertCount(1, PageBody::query(
            $form,
            './/select[@id="' . Tablespace::FORM_ID_OWNER . '"]/option[@value="'
                . rawurlencode(self::bootstrapSuperuser()) . '"]',
        ));
    }

    public function testAfterAFailedAlterTheFormKeepsTheLoadedLocation(): void
    {
        // PostgreSQL cannot move a tablespace. pg_default lies in the data directory, which has an empty location.
        self::postTheForm(location: '/srv/elsewhere');

        self::assertSame('', PageBody::fieldValue(self::form(), Tablespace::FORM_ID_LOCATION));
    }

    public function testAfterAFailedAlterWithoutANameTheFormShowsTheLoadedName(): void
    {
        // A tablespace needs a name, and blanks are none.
        self::postTheForm(name: ' ');

        self::assertSame(self::TABLESPACE, PageBody::fieldValue(self::form(), Tablespace::FORM_ID_NAME));
    }

    public function testAfterAFailedAlterTheFormKeepsTheNameZero(): void
    {
        // PHP's empty() takes "0" for an empty string, PostgreSQL takes it as a name.
        self::postTheForm(name: '0');

        self::assertSame('0', PageBody::fieldValue(self::form(), Tablespace::FORM_ID_NAME));
    }

    public function testAfterAnAlterWithoutANameThePageSaysItFailed(): void
    {
        // The alter fails before it reaches PostgreSQL, so pg_default stays as it is and no SQL error is shown.
        self::postTheForm(name: ' ');

        self::assertSame(
            ['Tablespace alteration failed.'],
            PageBody::messages(PageBody::afterPost(AlterTablespace::class)),
        );
    }

    public function testAfterAFailedAlterThePageStillShowsTheErrorOfPostgreSql(): void
    {
        // PostgreSQL cannot alter a tablespace that does not exist.
        $_GET['tablespace'] = self::MISSING_TABLESPACE;
        self::postTheForm(name: self::MISSING_TABLESPACE);

        $errors = PageBody::query(PageBody::afterPost(AlterTablespace::class), './/pre[@class="error"]');

        self::assertCount(1, $errors);
        self::assertStringContainsString(self::MISSING_TABLESPACE, $errors[0]->textContent);
    }

    public function testAnAlterChangesTheTablespaceThatThePageShowedAndKeepsItsControlCharacters(): void
    {
        // Without its control characters, it has the name of the other tablespace.
        $tablespace = "\x1B" . self::alteredTablespace() . "\n";
        self::createTablespace($tablespace);
        self::createTablespace(self::alteredTablespace());

        try {
            $_GET['tablespace'] = $tablespace;
            // Nobody edited the name, but the field can lose the control characters, and browsers remove line breaks.
            self::postTheForm(name: self::alteredTablespace(), comment: 'Entered comment');

            PageRedirect::afterPost(AlterTablespace::class);

            self::assertSame('Entered comment', self::commentOf($tablespace));
            self::assertSame('', self::commentOf(self::alteredTablespace()));
        } finally {
            self::dropTablespace($tablespace);
            self::dropTablespace(self::alteredTablespace());
        }
    }

    #[TestWith(["Line 1\nLine 3", "Line 1\nLine 2"])]
    #[TestWith(["Line 1\r\nLine 2", "Line 1\r\nLine 2"])]
    public function testAnAlterStoresLineFeedsAndKeepsTheLineBreaksOfAnUnchangedComment(
        string $stored,
        string $expected,
    ): void {
        self::createTablespace(self::alteredTablespace());

        try {
            RunningServer::connection()->setCommentForTablespace(self::alteredTablespace(), $stored);
            $_GET['tablespace'] = self::alteredTablespace();
            self::postTheForm(name: self::alteredTablespace(), comment: "Line 1\r\nLine 2");

            PageRedirect::afterPost(AlterTablespace::class);

            self::assertSame($expected, self::commentOf(self::alteredTablespace()));
        } finally {
            self::dropTablespace(self::alteredTablespace());
        }
    }

    public function testAnAlterGivesTheTablespaceToTheChosenOwner(): void
    {
        $this->otherOwner = OtherOwner::create();
        self::createTablespace(self::alteredTablespace());

        try {
            $_GET['tablespace'] = self::alteredTablespace();
            self::postTheForm(name: self::alteredTablespace(), owner: OtherOwner::name());

            PageRedirect::afterPost(AlterTablespace::class);

            self::assertSame(
                OtherOwner::name(),
                (string)RunningServer::connection()->getTablespace(self::alteredTablespace())?->Owner,
            );
        } finally {
            self::dropTablespace(self::alteredTablespace());
        }
    }

    public function testAnAlterWithAnEditedNameRenamesTheTablespaceAndLeadsToTheListWithAMessage(): void
    {
        $newName = self::alteredTablespace() . '_renamed';
        self::createTablespace(self::alteredTablespace());
        // Removes what an aborted run of this thread left behind.
        self::dropTablespace($newName);

        try {
            $_GET['tablespace'] = self::alteredTablespace();
            self::postTheForm(name: $newName, comment: 'Entered comment');

            self::assertSame(
                [
                    'tablespaces.php',
                    ['message' => 'Tablespace altered.', 'server' => RunningServer::id(), 'subject' => 'server'],
                ],
                PageRedirect::afterPost(AlterTablespace::class),
            );
            self::assertSame('Entered comment', self::commentOf($newName));
            self::assertNull(self::commentOf(self::alteredTablespace()));
        } finally {
            self::dropTablespace($newName);
            self::dropTablespace(self::alteredTablespace());
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'server' => RunningServer::id(),
            'tablespace' => self::TABLESPACE,
        ];
        $_POST = [];
        RunningServer::logIn();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->otherOwner?->drop();

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * The form as it comes back after a failed alter. PageBody::of() leaves out the constructor, so pg_default is not
     * altered. A value that is not given is the one the form showed.
     */
    private static function postTheForm(
        string $name = self::TABLESPACE,
        ?string $owner = null,
        string $location = '',
        string $comment = '',
    ): void {
        $_POST = [
            Tablespace::FORM_ID_COMMENT => $comment,
            Tablespace::FORM_ID_LOCATION => $location,
            Tablespace::FORM_ID_NAME => $name,
            Tablespace::FORM_ID_OWNER => rawurlencode($owner ?? self::bootstrapSuperuser()),
        ];
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(PageBody::of(AlterTablespace::class), 'form');
    }

    /**
     * @return list<array{string, string}> The name and the value of each button.
     */
    private static function buttons(\DOMElement $form): array
    {
        return array_map(
            static fn (\DOMElement $input): array => [$input->getAttribute('name'), $input->getAttribute('value')],
            PageBody::query($form, './/input[@type="submit"]'),
        );
    }

    /**
     * The superuser that created the database cluster, who owns pg_default. Its name differs between installations.
     */
    private static function bootstrapSuperuser(): string
    {
        // PostgreSQL gives the bootstrap superuser the fixed oid 10.
        $statement = RunningServer::connection()->query('SELECT rolname FROM pg_catalog.pg_roles WHERE oid = 10');
        self::assertNotFalse($statement);
        $rolname = $statement->fetchColumn();
        self::assertIsString($rolname);

        return $rolname;
    }

    private static function group(): string
    {
        return TestEnvironment::perThread('ppa_test_tablespace_group');
    }

    private static function tablespaceOfAGroup(): string
    {
        return TestEnvironment::perThread('ppa_test_tablespace_of_a_group');
    }

    private static function alteredTablespace(): string
    {
        return TestEnvironment::perThread('ppa_test_altered_tablespace');
    }

    private static function createTablespace(string $tablespace): void
    {
        // Removes what an aborted run of this thread left behind.
        self::dropTablespace($tablespace);
        $connection = RunningServer::connection();
        // PostgreSQL puts an in-place tablespace into its data directory, so it needs no empty directory.
        $connection->exec('SET allow_in_place_tablespaces = true');
        $connection->exec('CREATE TABLESPACE "' . $tablespace . '" LOCATION \'\'');
    }

    private static function dropTablespace(string $tablespace): void
    {
        RunningServer::connection()->exec('DROP TABLESPACE IF EXISTS "' . $tablespace . '"');
    }

    /**
     * @return ?string Null when no tablespace has the name.
     */
    private static function commentOf(string $tablespace): ?string
    {
        $found = RunningServer::connection()->getTablespace($tablespace);

        return is_null($found)
            ? null
            : (string)$found->Comment;
    }

    private static function dropTheTablespaceOfAGroup(PhpPgAdminConnection $connection): void
    {
        // The group cannot be dropped while it owns the tablespace.
        $connection->exec('DROP TABLESPACE IF EXISTS "' . self::tablespaceOfAGroup() . '"');
        $connection->exec('DROP ROLE IF EXISTS "' . self::group() . '"');
    }
}
