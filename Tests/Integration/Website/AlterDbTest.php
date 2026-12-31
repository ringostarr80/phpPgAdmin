<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Website\AlterDb;
use PHPUnit\Framework\Attributes\{CoversMethod, DataProvider};
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversMethod(AlterDb::class, 'buildHtmlBody')]
#[CoversMethod(AlterDb::class, 'handlePostRequest')]
#[CoversMethod(AlterDb::class, 'readStoredValues')]
#[CoversMethod(PhpPgAdminConnection::class, 'getDatabaseOwner')]
final class AlterDbTest extends TestCase
{
    /**
     * With a bare & and an entity reference, which the form shows as they are.
     */
    private const COMMENT = 'R&D, written R&amp;D in HTML';

    private const MISSING_DATABASE = 'ppa_test_missing_database';

    public function testTheFormShowsTheNameTheOwnerAndTheCommentOfTheDatabase(): void
    {
        $form = self::form();

        self::assertSame(self::database(), PageBody::fieldValue($form, 'newname'));
        self::assertSame([rawurlencode(self::owner())], PageBody::selectedValues($form, 'owner'));
        self::assertSame(self::COMMENT, PageBody::fieldValue($form, 'dbcomment'));
    }

    public function testTheFormShowsAnOwnerThatCannotLogIn(): void
    {
        $connection = RunningServer::connection();
        // Like a group role that owns the database.
        $connection->exec('ALTER ROLE "' . self::owner() . '" NOLOGIN');

        try {
            self::assertSame([rawurlencode(self::owner())], PageBody::selectedValues(self::form(), 'owner'));
        } finally {
            $connection->exec('ALTER ROLE "' . self::owner() . '" LOGIN');
        }
    }

    public function testTheFormForADatabaseThatDoesNotExistHasNoOwnerSelected(): void
    {
        // Like a database that was dropped after the list of databases was shown.
        $_GET['database'] = self::MISSING_DATABASE;

        $form = self::form();

        self::assertSame(self::MISSING_DATABASE, PageBody::fieldValue($form, 'newname'));
        self::assertSame([], PageBody::selectedValues($form, 'owner'));
        self::assertSame(['server', 'formVersion'], array_column(PageBody::hiddenFields($form), 0));
    }

    public function testTheFormOffersTheRolesOfTheServerAsOwnersInTheOrderOfTheirNames(): void
    {
        $options = PageBody::query(self::form(), './/select[@id="owner"]/option');
        $values = array_map(
            static fn (\DOMElement $option): string => rawurldecode($option->getAttribute('value')),
            $options,
        );
        $texts = array_map(static fn (\DOMElement $option): string => $option->textContent, $options);
        $sortedValues = $values;
        sort($sortedValues, SORT_STRING);

        // Besides these two, the server has the roles of the tests running at the same time.
        self::assertContains(self::owner(), $values);
        self::assertContains(self::roleWithoutLogin(), $values);
        self::assertSame($sortedValues, $values);
        self::assertSame($values, $texts);
    }

    public function testTheFormOffersARoleWithAnExpiryDateThatPhpCannotParse(): void
    {
        RunningServer::connection()->exec(
            'ALTER ROLE "' . self::roleWithoutLogin() . "\" VALID UNTIL '2031-12-31 04:05'",
        );

        // PHP takes 31/12/2031 for a day in the 31st month.
        $form = RunningServer::withDateStyle('sql,dmy', self::form(...));

        self::assertCount(1, PageBody::query(
            $form,
            './/select[@id="owner"]/option[@value="' . rawurlencode(self::roleWithoutLogin()) . '"]',
        ));
    }

    public function testTheFormShowsNoValuesOfTheUrl(): void
    {
        $version = PageBody::hiddenFields(self::form());
        $_GET += [
            'dbcomment' => 'Comment of the URL',
            'formVersion' => 'another version',
            'newname' => self::renamedDatabase(),
            'owner' => rawurlencode(self::roleWithoutLogin()),
        ];

        $form = self::form();

        self::assertSame(self::database(), PageBody::fieldValue($form, 'newname'));
        self::assertSame([rawurlencode(self::owner())], PageBody::selectedValues($form, 'owner'));
        self::assertSame(self::COMMENT, PageBody::fieldValue($form, 'dbcomment'));
        self::assertSame($version, PageBody::hiddenFields($form));
    }

    public function testAnAlterStoresTheEnteredValuesAndLeadsToTheDatabases(): void
    {
        $connection = RunningServer::connection();
        $_POST = self::posted([
            // Browsers post every line break of a textarea as CRLF.
            'dbcomment' => "Line 1\r\nLine 2",
            'newname' => self::renamedDatabase(),
            'owner' => rawurlencode(self::roleWithoutLogin()),
        ]);

        try {
            self::assertSame(
                ['all_db.php', ['server' => RunningServer::id(), 'subject' => 'server']],
                PageRedirect::afterPost(AlterDb::class),
            );
            self::assertSame(self::roleWithoutLogin(), $connection->getDatabaseOwner(self::renamedDatabase()));
            self::assertSame("Line 1\nLine 2", $connection->getDatabaseComment(self::renamedDatabase()));
        } finally {
            self::restoreTheDatabase();
        }
    }

    public function testAfterAFailedAlterThePageSaysSoWithTheErrorOfPostgreSql(): void
    {
        $_POST = self::posted(['owner' => 'ppa_test_missing_role']);

        $messages = PageBody::messages(PageBody::afterPost(AlterDb::class));

        self::assertCount(1, $messages);
        self::assertStringStartsWith('Database alter failed. - ', $messages[0]);
        // The error names the role in every language.
        self::assertStringContainsString('ppa_test_missing_role', $messages[0]);
    }

    public function testAfterAFailedAlterTheFormShowsTheEnteredValues(): void
    {
        $_POST = self::posted([
            'dbcomment' => "Line 1\r\nLine 2",
            // The server has this one already.
            'newname' => 'template1',
            'owner' => rawurlencode(self::roleWithoutLogin()),
        ]);

        $body = PageBody::afterPost(AlterDb::class);
        $form = PageBody::onlyElement($body, 'form');

        self::assertCount(1, PageBody::messages($body));
        self::assertSame('template1', PageBody::fieldValue($form, 'newname'));
        self::assertSame([rawurlencode(self::roleWithoutLogin())], PageBody::selectedValues($form, 'owner'));
        self::assertSame("Line 1\nLine 2", PageBody::fieldValue($form, 'dbcomment'));
    }

    /**
     * Another user can drop a role while the form offers it.
     */
    public function testAfterAFailedAlterTheFormStillSelectsAnOwnerThatIsGone(): void
    {
        $_POST = self::posted(['owner' => rawurlencode('ppa_test_R&D_missing_role')]);

        $form = PageBody::onlyElement(PageBody::afterPost(AlterDb::class), 'form');

        self::assertSame([rawurlencode('ppa_test_R&D_missing_role')], PageBody::selectedValues($form, 'owner'));
        // The owner of the database stays among the choices.
        self::assertCount(1, PageBody::query(
            $form,
            './/select[@id="owner"]/option[@value="' . rawurlencode(self::owner()) . '"]',
        ));
    }

    /**
     * The form posts its unedited fields too, with the values from when it was opened.
     *
     * @param string $change With placeholders for the names of the database and of another role.
     */
    #[DataProvider('changesOfOthers')]
    public function testAnAlterRefusesAFormThatWasOpenedBeforeTheDatabaseChanged(string $change): void
    {
        $connection = RunningServer::connection();
        $_POST = self::posted(['dbcomment' => "Line 1\r\nLine 2", 'newname' => self::renamedDatabase()]);
        $version = PageBody::hiddenFields(self::form());

        try {
            $connection->exec(sprintf($change, self::database(), self::roleWithoutLogin()));
            $changed = self::ownerAndComment();
            self::assertNotSame([self::owner(), self::COMMENT], $changed);

            self::assertNull(PageRedirect::afterPost(AlterDb::class));
            $body = PageBody::afterPost(AlterDb::class);
            $form = PageBody::onlyElement($body, 'form');

            self::assertSame($changed, self::ownerAndComment());
            self::assertSame(
                [
                    'Database alter failed. - It was changed after this form was opened.'
                        . ' Open the form again to see its current values.',
                ],
                PageBody::messages($body),
            );
            self::assertSame(self::renamedDatabase(), PageBody::fieldValue($form, 'newname'));
            self::assertSame([rawurlencode(self::owner())], PageBody::selectedValues($form, 'owner'));
            self::assertSame("Line 1\nLine 2", PageBody::fieldValue($form, 'dbcomment'));
            // With the new version, posting the form once more would undo the change.
            self::assertSame($version, PageBody::hiddenFields($form));
        } finally {
            self::restoreTheDatabase();
        }
    }

    /**
     * Like a database that was dropped or renamed after the form was opened.
     */
    public function testAnAlterOfADatabaseThatIsGoneFailsWithTheErrorOfPostgreSql(): void
    {
        $_POST = self::posted(['newname' => self::MISSING_DATABASE]);
        $hiddenFields = PageBody::hiddenFields(self::form());
        $_GET['database'] = self::MISSING_DATABASE;

        $body = PageBody::afterPost(AlterDb::class);
        $messages = PageBody::messages($body);

        self::assertCount(1, $messages);
        self::assertStringStartsWith('Database alter failed. - ', $messages[0]);
        // The error names the database in every language.
        self::assertStringContainsString(self::MISSING_DATABASE, $messages[0]);
        // Without the version, the form could undo what somebody else changed before they brought the database back.
        self::assertSame($hiddenFields, PageBody::hiddenFields($body));
    }

    /**
     * PHP drops all the fields of a form that is larger than post_max_size.
     */
    public function testAFormThatArrivesWithoutItsFieldsAltersNothingAndSaysSo(): void
    {
        $version = PageBody::hiddenFields(self::form());

        self::assertNull(PageRedirect::afterPost(AlterDb::class));
        $body = PageBody::afterPost(AlterDb::class);

        self::assertSame(
            [
                'Database alter failed. - The fields of the form did not arrive.'
                    . ' The form may be larger than PHP accepts (post_max_size).',
            ],
            PageBody::messages($body),
        );
        self::assertSame([self::owner(), self::COMMENT], self::ownerAndComment());
        // The form shows the database as it is, so it can be posted again.
        self::assertSame($version, PageBody::hiddenFields($body));
    }

    /**
     * Like a form that was opened before the page had a version. Next to the current version, the entered values would
     * undo with the next post what somebody else changed.
     */
    public function testAFormThatArrivesWithoutItsVersionAltersNothingAndShowsTheDatabaseAsItIs(): void
    {
        $hiddenFields = PageBody::hiddenFields(self::form());
        $_POST = self::posted([
            'dbcomment' => 'Entered comment',
            'newname' => self::renamedDatabase(),
            'owner' => rawurlencode(self::roleWithoutLogin()),
        ]);
        unset($_POST['formVersion']);

        self::assertNull(PageRedirect::afterPost(AlterDb::class));
        $form = PageBody::onlyElement(PageBody::afterPost(AlterDb::class), 'form');

        self::assertSame([self::owner(), self::COMMENT], self::ownerAndComment());
        self::assertSame(self::database(), PageBody::fieldValue($form, 'newname'));
        self::assertSame([rawurlencode(self::owner())], PageBody::selectedValues($form, 'owner'));
        self::assertSame(self::COMMENT, PageBody::fieldValue($form, 'dbcomment'));
        self::assertSame($hiddenFields, PageBody::hiddenFields($form));
    }

    public function testAnAlterWithoutANameFailsAndKeepsTheDatabaseAsItIs(): void
    {
        $_POST = self::posted(['dbcomment' => 'Entered comment']);
        unset($_POST['newname']);

        self::assertSame(['Database alter failed.'], PageBody::messages(PageBody::afterPost(AlterDb::class)));
        self::assertSame([self::owner(), self::COMMENT], self::ownerAndComment());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function changesOfOthers(): array
    {
        return [
            'another comment' => ['COMMENT ON DATABASE "%1$s" IS \'Comment of somebody else\''],
            'another owner' => ['ALTER DATABASE "%1$s" OWNER TO "%2$s"'],
            'no comment' => ['COMMENT ON DATABASE "%1$s" IS NULL'],
        ];
    }

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        RunningServer::logIn();
        $connection = RunningServer::connection();

        // Removes what an aborted run of this thread left behind.
        self::dropTheDatabase();

        $connection->exec('CREATE ROLE "' . self::owner() . '" LOGIN');
        // Any role can own a database, so the form offers this one as well.
        $connection->exec('CREATE ROLE "' . self::roleWithoutLogin() . '" NOLOGIN');
        // template0 takes no connections, so the tests running at the same time do not keep it from being copied.
        $connection->exec(
            'CREATE DATABASE "' . self::database() . '" TEMPLATE template0 OWNER "' . self::owner() . '"',
        );
        $connection->exec('COMMENT ON DATABASE "' . self::database() . '" IS \'' . self::COMMENT . '\'');

        $_SESSION = [];
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        RunningServer::logIn();
        self::dropTheDatabase();

        $_SESSION = [];
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'database' => self::database(),
            'server' => RunningServer::id(),
        ];
        $_POST = [];
        RunningServer::logIn();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * Like its owner, named with an &, which the form shows as it is. Every dropped database forces a checkpoint,
     * which the parallel threads of Infection wait for in turn, so the tests share one database.
     */
    private static function database(): string
    {
        return TestEnvironment::perThread('ppa_test_R&D_altered_database');
    }

    private static function renamedDatabase(): string
    {
        return TestEnvironment::perThread('ppa_test_renamed_altered_database');
    }

    private static function owner(): string
    {
        return TestEnvironment::perThread('ppa_test_R&D_altered_owner');
    }

    private static function roleWithoutLogin(): string
    {
        return TestEnvironment::perThread('ppa_test_altered_role_without_login');
    }

    private static function dropTheDatabase(): void
    {
        $connection = RunningServer::connection();

        $connection->exec('DROP DATABASE IF EXISTS "' . self::database() . '"');
        $connection->exec('DROP DATABASE IF EXISTS "' . self::renamedDatabase() . '"');
        $connection->exec('DROP ROLE IF EXISTS "' . self::owner() . '"');
        $connection->exec('DROP ROLE IF EXISTS "' . self::roleWithoutLogin() . '"');
    }

    /**
     * The other tests need the database as it was, also when an alter failed.
     */
    private static function restoreTheDatabase(): void
    {
        $connection = RunningServer::connection();
        $name = is_null($connection->getDatabaseOwner(self::renamedDatabase()))
            ? self::database()
            : self::renamedDatabase();

        $connection->alterDatabase($name, self::database(), self::owner(), self::COMMENT);
    }

    /**
     * @return array{?string, string}
     */
    private static function ownerAndComment(): array
    {
        $connection = RunningServer::connection();

        return [$connection->getDatabaseOwner(self::database()), $connection->getDatabaseComment(self::database())];
    }

    /**
     * The fields of the form as a browser posts them after it was opened now.
     *
     * @param array<string, string> $entered The values of the edited fields.
     * @return array<mixed>
     */
    private static function posted(array $entered): array
    {
        return [
            'dbcomment' => self::COMMENT,
            'newname' => self::database(),
            'owner' => rawurlencode(self::owner()),
            ...PageBody::postedHiddenFields(self::form()),
            ...$entered,
        ];
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(PageBody::of(AlterDb::class), 'form');
    }
}
