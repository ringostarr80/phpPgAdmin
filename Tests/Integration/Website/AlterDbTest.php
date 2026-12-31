<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Website\AlterDb;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversMethod(AlterDb::class, 'buildHtmlBody')]
#[CoversMethod(AlterDb::class, 'handlePostRequest')]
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
        $_GET += [
            'dbcomment' => 'Comment of the URL',
            'newname' => self::renamedDatabase(),
            'owner' => rawurlencode(self::roleWithoutLogin()),
        ];

        $form = self::form();

        self::assertSame(self::database(), PageBody::fieldValue($form, 'newname'));
        self::assertSame([rawurlencode(self::owner())], PageBody::selectedValues($form, 'owner'));
        self::assertSame(self::COMMENT, PageBody::fieldValue($form, 'dbcomment'));
    }

    public function testAnAlterStoresTheEnteredValuesAndLeadsToTheDatabases(): void
    {
        $connection = RunningServer::connection();
        $_POST = [
            // Browsers post every line break of a textarea as CRLF.
            'dbcomment' => "Line 1\r\nLine 2",
            'newname' => self::renamedDatabase(),
            'owner' => rawurlencode(self::roleWithoutLogin()),
        ];

        try {
            self::assertSame(
                ['all_db.php', ['server' => RunningServer::id(), 'subject' => 'server']],
                PageRedirect::afterPost(AlterDb::class),
            );
            self::assertSame(self::roleWithoutLogin(), $connection->getDatabaseOwner(self::renamedDatabase()));
            self::assertSame("Line 1\nLine 2", $connection->getDatabaseComment(self::renamedDatabase()));
        } finally {
            // The other tests need the database as it was, also when the alter failed.
            $name = is_null($connection->getDatabaseOwner(self::renamedDatabase()))
                ? self::database()
                : self::renamedDatabase();
            $connection->alterDatabase($name, self::database(), self::owner(), self::COMMENT);
        }
    }

    public function testAfterAFailedAlterThePageSaysSoWithTheErrorOfPostgreSql(): void
    {
        $_POST = [
            'dbcomment' => self::COMMENT,
            'newname' => self::database(),
            'owner' => 'ppa_test_missing_role',
        ];

        $messages = PageBody::messages(PageBody::afterPost(AlterDb::class));

        self::assertCount(1, $messages);
        self::assertStringStartsWith('Database alter failed. - ', $messages[0]);
        // The error names the role in every language.
        self::assertStringContainsString('ppa_test_missing_role', $messages[0]);
    }

    public function testAfterAFailedAlterTheFormShowsTheEnteredValues(): void
    {
        $_POST = [
            'dbcomment' => "Line 1\r\nLine 2",
            // The server has this one already.
            'newname' => 'template1',
            'owner' => rawurlencode(self::roleWithoutLogin()),
        ];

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
        $_POST = [
            'dbcomment' => self::COMMENT,
            'newname' => self::database(),
            'owner' => rawurlencode('ppa_test_R&D_missing_role'),
        ];

        $form = PageBody::onlyElement(PageBody::afterPost(AlterDb::class), 'form');

        self::assertSame([rawurlencode('ppa_test_R&D_missing_role')], PageBody::selectedValues($form, 'owner'));
        // The owner of the database stays among the choices.
        self::assertCount(1, PageBody::query(
            $form,
            './/select[@id="owner"]/option[@value="' . rawurlencode(self::owner()) . '"]',
        ));
    }

    public function testAnAlterWithoutTheFieldsOfTheFormFailsAndKeepsTheDatabaseAsItIs(): void
    {
        // Like a form larger than post_max_size, of which PHP drops all fields.
        self::assertSame(['Database alter failed.'], PageBody::messages(PageBody::afterPost(AlterDb::class)));
        self::assertSame(self::COMMENT, RunningServer::connection()->getDatabaseComment(self::database()));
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

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(PageBody::of(AlterDb::class), 'form');
    }
}
