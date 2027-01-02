<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use PhpPgAdmin\Config;
use PhpPgAdmin\Database\{PhpPgAdminConnection, ScramSha256};
use PhpPgAdmin\DDD\Entities\{Server, ServerSession};
use PhpPgAdmin\DDD\ValueObjects\Server\{DatabaseName, Host, Name, Port};
use PhpPgAdmin\DDD\ValueObjects\ServerSession\{Password, Username};
use PhpPgAdmin\DDD\ValueObjects\{Role, Tablespace};
use PhpPgAdmin\DDD\ValueObjects\Role\{Expiry, Memberships};
use PhpPgAdmin\DDD\ValueObjects\Tablespace\{Comment, Location, Name as TablespaceName, Owner};
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{NameZero, RunningServer, TestEnvironment};

#[CoversClass(PhpPgAdminConnection::class)]
final class PhpPgAdminConnectionTest extends TestCase
{
    private const USER_PASSWORD = 'ppa_test_user';

    private const ROLE_PASSWORD = 'ppa_test_role';

    private const COMMENT_OF_THE_DATABASE = 'The database of the user';

    private const COMMENT_WITH_QUOTES = 'It\'s "quoted"';

    /**
     * PostgreSQL stores a comment as it is given, with the blanks and line breaks around it.
     */
    private const COMMENT_WITH_BLANKS = "  Old data\n";

    /**
     * Browsers post every line break of a textarea as CRLF, whatever line breaks the comment had before.
     */
    private const COMMENT_AS_POSTED = "Line 1\r\nLine 2";

    private const COMMENT_WITH_LF = "Line 1\nLine 2";

    /**
     * PostgreSQL rejects a location with a single quote itself, with this SQLSTATE (invalid_name).
     */
    private const SQLSTATE_INVALID_NAME = '42602';

    /**
     * The SQLSTATE of a missing directory (undefined_file).
     */
    private const SQLSTATE_UNDEFINED_FILE = '58P01';

    /**
     * The SQLSTATE of a role that does not exist (undefined_object).
     */
    private const SQLSTATE_UNDEFINED_OBJECT = '42704';

    /**
     * The SQLSTATE of a text that is no date (invalid_datetime_format).
     */
    private const SQLSTATE_INVALID_DATE = '22007';

    /**
     * The SQLSTATE of a locale that the server does not have (wrong_object_type).
     */
    private const SQLSTATE_INVALID_LOCALE = '42809';

    /**
     * The SQLSTATE of a grant that other grants depend on (dependent_objects_still_exist).
     */
    private const SQLSTATE_DEPENDENT_GRANTS = '2BP01';

    private const MISSING_ROLE = 'ppa_test_missing_role';

    /**
     * The connection that created the user, which drops it again after the test.
     */
    private ?PhpPgAdminConnection $administrator = null;

    /**
     * Whether the test created tablespaces, which are dropped again after it.
     */
    private bool $createsTablespaces = false;

    /**
     * Whether the test created roles, which are dropped again after it.
     */
    private bool $createsRoles = false;

    private ?NameZero $nameZero = null;

    public function testLoginDataIsValidForTheRunningServer(): void
    {
        self::assertTrue(self::loginDataIsValid(self::configuredServer(TestEnvironment::RUNNING_SERVER_DESC)));
    }

    public function testLoginDataIsInvalidForTheNotRunningServer(): void
    {
        $server = self::configuredServer(TestEnvironment::NOT_RUNNING_SERVER_DESC);

        // loginDataIsValid() logs the connection error.
        $this->expectErrorLog();

        self::assertFalse(self::loginDataIsValid($server));
    }

    public function testLoginDataIsValidForARoleWithoutADatabaseOfItsOwnName(): void
    {
        // A connection that names no database goes to the database named like the role, which most roles do not have.
        $this->createTheUser();

        self::assertTrue(self::loginDataIsValid(
            self::configuredServer(TestEnvironment::RUNNING_SERVER_DESC),
            self::user(),
            self::USER_PASSWORD,
        ));
    }

    public function testLoginDataIsInvalidForADatabaseWhoseNamePdoWouldChange(): void
    {
        $this->expectErrorLog();

        self::assertFalse(self::loginDataIsValid(
            self::configuredServer(TestEnvironment::RUNNING_SERVER_DESC),
            database: 'template1;',
        ));
    }

    /**
     * PDO leaves out the user or the password of the login when it finds "user=" or "password=" in the DSN.
     */
    #[TestWith(["ppa_test a'b\\c=d"])]
    #[TestWith(['ppa_test user=a'])]
    #[TestWith(['ppa_test password=a'])]
    public function testTheLoginAndThePagesConnectToADatabaseByExactlyItsName(string $name): void
    {
        $name = TestEnvironment::perThread($name);
        $administrator = self::connection();
        // Removes what an aborted run of this thread left behind.
        $administrator->exec("DROP DATABASE IF EXISTS \"{$name}\"");
        $administrator->exec("CREATE DATABASE \"{$name}\" TEMPLATE template0");

        try {
            $loginDataIsValid = self::loginDataIsValid(
                self::configuredServer(TestEnvironment::RUNNING_SERVER_DESC),
                database: $name,
            );
            $currentDatabase = self::currentDatabase(self::connection($name));
            $currentUser = self::queryValue(self::connection($name), 'SELECT current_user');
        } finally {
            $administrator->exec("DROP DATABASE \"{$name}\"");
        }

        self::assertTrue($loginDataIsValid);
        self::assertSame($name, $currentDatabase);
        self::assertSame(self::queryValue($administrator, 'SELECT current_user'), $currentUser);
    }

    public function testTheStackTraceOfAFailedConnectionDoesNotShowThePassword(): void
    {
        $server = self::configuredServer(TestEnvironment::NOT_RUNNING_SERVER_DESC);
        // With the values of php.ini-production, a stack trace has no arguments at all, or only "..." for a string.
        $ignoresArguments = (string)ini_set('zend.exception_ignore_args', '0');
        $maximumStringLength = (string)ini_set('zend.exception_string_param_max_len', '20');

        try {
            PhpPgAdminConnection::create(
                host: (string)$server->Host,
                port: $server->Port->Value,
                sslmode: $server->SslMode->value,
                user: 'trace_user',
                password: 'trace_password',
                database: (string)$server->DefaultDb,
            );
            self::fail('The server should not be running.');
        } catch (\PDOException $e) {
            $trace = $e->getTraceAsString();
        } finally {
            ini_set('zend.exception_ignore_args', $ignoresArguments);
            ini_set('zend.exception_string_param_max_len', $maximumStringLength);
        }

        self::assertStringContainsString('trace_user', $trace);
        self::assertStringNotContainsString('trace_password', $trace);
    }

    public function testCreateFromServerSessionConnectsToTheDefaultDatabaseOfTheServerByDefault(): void
    {
        // Like the legacy pages and the login check, so a user who may not connect to postgres can use the pages.
        self::assertSame('template1', self::currentDatabase(self::connection(defaultDb: 'template1')));
    }

    public function testCreateFromServerSessionConnectsToTheGivenDatabase(): void
    {
        self::assertSame('template1', self::currentDatabase(self::connection('template1')));
    }

    public function testCreateFromServerSessionKeepsALineBreakInTheNameOfTheDatabase(): void
    {
        // PostgreSQL 19 refuses to create such a database, but names it in the error when it does not exist.
        $name = "ppa_test_missing\ndatabase";

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage($name);

        self::connection($name);
    }

    #[TestWith(['template1;'])]
    #[TestWith(["template1\0"])]
    public function testCreateFromServerSessionRefusesADatabaseWhoseNamePdoWouldChange(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot open a database with a semicolon or a null byte in its name.');

        self::connection($name);
    }

    public function testCreateFromServerSessionConfiguresTheConnection(): void
    {
        $connection = self::connection('template1');

        self::assertSame('UTF8', self::queryValue($connection, 'SHOW client_encoding'));
        self::assertSame('escape', self::queryValue($connection, 'SHOW bytea_output'));

        $statement = $connection->query('SELECT 1 AS one');
        self::assertNotFalse($statement);
        self::assertSame(['one' => 1], $statement->fetch(), 'Rows are fetched as associative arrays.');
    }

    public function testCreateFromServerSessionConnectsAsTheRoleWithTheBlanksAroundItsName(): void
    {
        // The login checks the name with its blanks, so the pages connect with them too.
        $this->createThePaddedUser();

        $connection = self::logInAs(self::paddedUserName(), self::USER_PASSWORD);

        self::assertSame(self::paddedUserName(), self::queryValue($connection, 'SELECT current_user'));
    }

    public function testGetLanguagesListsTheProceduralLanguages(): void
    {
        $languages = self::languagesByName(self::connection()->getLanguages());

        self::assertArrayHasKey('plpgsql', $languages);
        self::assertTrue($languages['plpgsql']->IsTrusted);
        self::assertSame('plpgsql_call_handler', $languages['plpgsql']->CallHandler);

        // show_system is off in the test configuration, which hides the built-in languages.
        self::assertArrayNotHasKey('c', $languages);
        self::assertArrayNotHasKey('internal', $languages);
        self::assertArrayNotHasKey('sql', $languages);
    }

    public function testGetLanguagesWithAllListsTheBuiltInLanguagesToo(): void
    {
        $languages = self::languagesByName(self::connection()->getLanguages(all: true));

        foreach (['c', 'internal', 'plpgsql', 'sql'] as $name) {
            self::assertArrayHasKey($name, $languages);
        }

        self::assertFalse($languages['c']->IsTrusted);
        self::assertTrue($languages['sql']->IsTrusted);
        // regproc shows the missing call handler of a built-in language as "-".
        self::assertSame('-', $languages['sql']->CallHandler);

        $names = array_keys($languages);
        $sortedNames = $names;
        sort($sortedNames, SORT_STRING);
        self::assertSame($sortedNames, $names, 'Languages are sorted by name.');
    }

    public function testGetDatabasesWithOwnedOnlyListsOnlyTheDatabasesOfTheUser(): void
    {
        $this->createTheUser();
        $this->createADatabaseOfTheUser();
        self::turnOn('owned_only');
        $connection = self::logInAs(self::user(), self::USER_PASSWORD);

        self::assertSame(
            [
                [
                    'datcollate' => 'C',
                    'datcomment' => self::COMMENT_OF_THE_DATABASE,
                    'datctype' => 'C',
                    'datencoding' => 'UTF8',
                    'datname' => self::databaseOfTheUser(),
                    'datowner' => self::user(),
                    'dbsize' => $this->sizeOfTheDatabaseOfTheUser(),
                    'tablespace' => 'pg_default',
                ],
            ],
            $connection->getDatabases(),
        );

        $this->makeTheDatabaseOfTheUserATemplate();

        // show_system is off in the test configuration, which hides the template.
        self::assertSame([], $connection->getDatabases());
    }

    public function testGetDatabasesWithoutOwnedOnlyListsTheDatabasesOfOtherUsersToo(): void
    {
        // owned_only is off in the test configuration.
        $this->createTheUser();
        $connection = self::logInAs(self::user(), self::USER_PASSWORD);

        $databases = array_column($connection->getDatabases(), 'datname');

        self::assertContains('postgres', $databases);
    }

    public function testGetDatabasesWithShowSystemListsTheTemplatesThatTakeConnections(): void
    {
        self::turnOn('show_system');

        $databases = array_column(self::connection()->getDatabases(), 'datname');

        self::assertContains('postgres', $databases);
        self::assertContains('template1', $databases);
        self::assertNotContains('template0', $databases);
    }

    public function testGetSchemaNamesListsTheSchemasOfTheUsersSortedByName(): void
    {
        $connection = self::connection();
        $schemaNames = [
            TestEnvironment::perThread('ppa_test_schema_b'),
            TestEnvironment::perThread('ppa_test_schema_a'),
        ];
        // In the transaction, which leaves nothing behind.
        $connection->beginTransaction();

        try {
            foreach ($schemaNames as $schemaName) {
                $connection->exec("CREATE SCHEMA \"{$schemaName}\"");
            }

            $names = $connection->getSchemaNames();
        } finally {
            $connection->rollBack();
        }

        foreach (['public', ...$schemaNames] as $schemaName) {
            self::assertContains($schemaName, $names);
        }

        // show_system is off in the test configuration, which hides the schemas of the system.
        foreach (['information_schema', 'pg_catalog', 'pg_toast'] as $schemaName) {
            self::assertNotContains($schemaName, $names);
        }

        $sortedNames = $names;
        // Like PostgreSQL sorts a name, by its bytes.
        sort($sortedNames, SORT_STRING);
        self::assertSame($sortedNames, $names);
    }

    public function testGetSchemaNamesWithShowSystemListsTheSchemasOfTheSystemButNotTheTemporaryOnes(): void
    {
        self::turnOn('show_system');
        $connection = self::connection();
        $connection->beginTransaction();

        try {
            // Creates the temporary schema of the session and the one of its TOAST.
            $connection->exec('CREATE TEMPORARY TABLE ppa_test_temporary (id integer)');
            $statement = $connection->query(
                "SELECT nspname FROM pg_catalog.pg_namespace
                    WHERE oid = pg_catalog.pg_my_temp_schema()
                        OR nspname = 'pg_toast_temp_' || substring(
                            (SELECT nspname FROM pg_catalog.pg_namespace WHERE oid = pg_catalog.pg_my_temp_schema())
                            FROM '[0-9]+$'
                        )
                    ORDER BY nspname",
            );
            self::assertNotFalse($statement);
            $temporarySchemaNames = $statement->fetchAll(\PDO::FETCH_COLUMN);
            $names = $connection->getSchemaNames();
        } finally {
            $connection->rollBack();
        }

        foreach (['information_schema', 'pg_catalog', 'public'] as $schemaName) {
            self::assertContains($schemaName, $names);
        }

        self::assertCount(2, $temporarySchemaNames);

        foreach (['pg_toast', ...$temporarySchemaNames] as $schemaName) {
            self::assertNotContains($schemaName, $names);
        }
    }

    public function testGetSearchPathListsTheSchemasInTheOrderOfTheSearchPath(): void
    {
        $connection = self::connection();
        $connection->exec('SET search_path TO public, information_schema');

        self::assertSame(['public', 'information_schema'], $connection->getSearchPath());
    }

    public function testGetSearchPathLeavesOutTheMissingSchemasAndTheImplicitOnes(): void
    {
        $connection = self::connection();
        // PostgreSQL searches pg_catalog first, although it is not in this search path.
        $connection->exec('SET search_path TO ppa_test_missing_schema, public');

        self::assertSame(['public'], $connection->getSearchPath());
    }

    public function testIsSuperUserIsTrueForASuperuser(): void
    {
        // The tests connect as a superuser, as they create roles and databases.
        self::assertTrue(self::connection()->isSuperUser());
    }

    public function testIsSuperUserIsFalseForAUserWhoIsNoSuperuser(): void
    {
        $this->createTheUser();

        self::assertFalse(self::logInAs(self::user(), self::USER_PASSWORD)->isSuperUser());
    }

    public function testIsSuperUserWithTheNameOfASuperuserIsTrueForAUserWhoIsNone(): void
    {
        $administrator = self::queryValue(self::connection(), 'SELECT current_user');
        self::assertIsString($administrator);
        $this->createTheUser();

        self::assertTrue(self::logInAs(self::user(), self::USER_PASSWORD)->isSuperUser($administrator));
    }

    public function testIsSuperUserWithTheNameOfAUserWhoIsNoSuperuserIsFalseForASuperuser(): void
    {
        $this->createTheUser();

        self::assertFalse(self::connection()->isSuperUser(self::user()));
    }

    public function testIsSuperUserWithTheNameOfARoleThatDoesNotExistIsFalse(): void
    {
        self::assertFalse(self::connection()->isSuperUser(self::MISSING_ROLE));
    }

    public function testIsSuperUserWithTheNameZeroAsksForTheUserZero(): void
    {
        // PHP's empty() takes "0" for an empty string, PostgreSQL takes it as a name.
        RunningServer::logIn();
        $this->nameZero = NameZero::take();
        $this->nameZero->createUser();

        // The user of the tests is a superuser, the user "0" is none.
        self::assertFalse(self::connection()->isSuperUser(NameZero::NAME));
    }

    public function testAlterDatabaseCommitsTheNewNameAndTheComment(): void
    {
        $this->createTheUser();
        $this->createADatabaseOfTheUser();
        $connection = self::connection();

        $connection->alterDatabase(
            dbName: self::databaseOfTheUser(),
            newName: self::renamedDatabaseOfTheUser(),
            comment: self::COMMENT_WITH_QUOTES,
        );

        // Another connection sees only what was committed.
        $comments = array_column(self::connection()->getDatabases(), 'datcomment', 'datname');
        self::assertArrayNotHasKey(self::databaseOfTheUser(), $comments);
        self::assertSame(self::COMMENT_WITH_QUOTES, $comments[self::renamedDatabaseOfTheUser()] ?? null);
    }

    public function testAlterDatabaseThatKeepsTheNameChangesOnlyTheOwnerAndTheComment(): void
    {
        $this->createTheUser();
        $this->createADatabaseOfTheUser();
        $connection = self::connection();
        $administrator = self::queryValue($connection, 'SELECT current_user');
        self::assertIsString($administrator);

        // PostgreSQL refuses to rename a database to its own name, as the name is taken. A comment of null removes it.
        $connection->alterDatabase(
            dbName: self::databaseOfTheUser(),
            newName: self::databaseOfTheUser(),
            newOwner: $administrator,
            comment: null,
        );

        $database = array_column($connection->getDatabases(), null, 'datname')[self::databaseOfTheUser()] ?? null;
        self::assertNotNull($database);
        self::assertSame($administrator, $database['datowner']);
        self::assertSame('', $database['datcomment']);
    }

    public function testAlterDatabaseChangesTheOwnerAfterTheChangesThatOnlyTheOwnerMayMake(): void
    {
        $this->createTheUser();
        $this->letTheUserGiveWhatItOwnsToTheGroup();
        $this->createADatabaseOfTheUser();

        self::logInAs(self::user(), self::USER_PASSWORD)->alterDatabase(
            dbName: self::databaseOfTheUser(),
            newName: self::renamedDatabaseOfTheUser(),
            newOwner: self::groupName(),
            comment: self::COMMENT_WITH_QUOTES,
        );

        $databases = array_column(self::connection()->getDatabases(), null, 'datname');
        $database = $databases[self::renamedDatabaseOfTheUser()] ?? null;
        self::assertNotNull($database);
        self::assertSame(self::groupName(), $database['datowner']);
        self::assertSame(self::COMMENT_WITH_QUOTES, $database['datcomment']);
    }

    #[TestWith([self::COMMENT_WITH_LF, self::COMMENT_AS_POSTED])]
    #[TestWith(["Line 1\rLine 2", self::COMMENT_AS_POSTED])]
    #[TestWith([self::COMMENT_AS_POSTED, self::COMMENT_WITH_LF])]
    public function testAlterDatabaseKeepsTheLineBreaksOfAnUnchangedComment(
        string $storedComment,
        string $comment,
    ): void {
        $this->createTheUser();
        $this->createADatabaseOfTheUser($storedComment);
        $connection = self::connection();

        $connection->alterDatabase(
            dbName: self::databaseOfTheUser(),
            newName: self::databaseOfTheUser(),
            comment: $comment,
        );

        self::assertSame($storedComment, $connection->getDatabaseComment(self::databaseOfTheUser()));
    }

    public function testAlterDatabaseThatRenamesItKeepsTheLineBreaksOfAnUnchangedComment(): void
    {
        $this->createTheUser();
        $this->createADatabaseOfTheUser(self::COMMENT_WITH_LF);
        $connection = self::connection();

        $connection->alterDatabase(
            dbName: self::databaseOfTheUser(),
            newName: self::renamedDatabaseOfTheUser(),
            comment: self::COMMENT_AS_POSTED,
        );

        self::assertSame(self::COMMENT_WITH_LF, $connection->getDatabaseComment(self::renamedDatabaseOfTheUser()));
    }

    public function testAlterDatabaseStoresAnEditedCommentWithTheLineBreaksItIsGiven(): void
    {
        $this->createTheUser();
        $this->createADatabaseOfTheUser(self::COMMENT_WITH_LF);
        $connection = self::connection();

        $connection->alterDatabase(
            dbName: self::databaseOfTheUser(),
            newName: self::databaseOfTheUser(),
            comment: "Line 1\r\nLine 3",
        );

        self::assertSame("Line 1\r\nLine 3", $connection->getDatabaseComment(self::databaseOfTheUser()));
    }

    public function testAlterDatabaseThatFailsUndoesWhatItChangedAndKeepsTheConnectionUsable(): void
    {
        $this->createTheUser();
        $this->createADatabaseOfTheUser();
        $connection = self::connection();

        // The rename works, then the owner fails, as there is no such role.
        try {
            $connection->alterDatabase(
                dbName: self::databaseOfTheUser(),
                newName: self::renamedDatabaseOfTheUser(),
                newOwner: self::MISSING_ROLE,
            );
            self::fail('The database got an owner that does not exist.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_UNDEFINED_OBJECT, $e->errorInfo[0] ?? null);
        }

        // An aborted transaction would refuse this query.
        $databases = array_column($connection->getDatabases(), 'datname');
        self::assertContains(self::databaseOfTheUser(), $databases);
        self::assertNotContains(self::renamedDatabaseOfTheUser(), $databases);
    }

    #[TestWith(['LC_COLLATE'])]
    #[TestWith(['LC_CTYPE'])]
    public function testCreateDatabaseHandsALocaleWithASingleQuoteOnToPostgreSql(string $option): void
    {
        $connection = self::connection();
        // Before PHP 8.4, PDO would take the question mark after a backslash and a quote for a placeholder.
        $locale = "ppa_test_it\\'s?.collation";
        // PostgreSQL drops what is in this schema at the end of the connection.
        $connection->exec("CREATE COLLATION pg_temp.\"{$locale}\" (PROVIDER = libc, LOCALE = 'C')");

        // This database exists already, so the test creates none, whatever PostgreSQL makes of the locale.
        try {
            $connection->createDatabase(
                database: 'postgres',
                encoding: '',
                lcCollate: $option === 'LC_COLLATE' ? $locale : '',
                lcCType: $option === 'LC_CTYPE' ? $locale : '',
            );
            self::fail('The database was created.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_INVALID_LOCALE, $e->errorInfo[0] ?? null);
            // The rest of the message depends on the language of the server.
            self::assertStringContainsString($option, $e->getMessage());
            self::assertStringContainsString($locale, $e->getMessage());
        }
    }

    public function testCreateTablespaceKeepsQuotesInTheNameAndTheComment(): void
    {
        $connection = $this->connectionForTablespaces();

        $connection->createTablespace(self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_QUOTES));

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::COMMENT_WITH_QUOTES, (string)$tablespace->Comment);
    }

    public function testCreateTablespaceKeepsTheBlanksAroundTheComment(): void
    {
        $connection = $this->connectionForTablespaces();

        $connection->createTablespace(self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_BLANKS));

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::COMMENT_WITH_BLANKS, (string)$tablespace->Comment);
    }

    public function testGetTablespaceKeepsTheBlanksAroundTheName(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::paddedTablespaceName()));

        $tablespace = $connection->getTablespace(self::paddedTablespaceName());

        self::assertNotNull($tablespace);
        self::assertSame(self::paddedTablespaceName(), (string)$tablespace->Name);
    }

    public function testGetTablespacesKeepsTheBlanksAroundTheNames(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::paddedTablespaceName()));

        $names = array_map(
            static fn (Tablespace $tablespace): string => (string)$tablespace->Name,
            $connection->getTablespaces(),
        );

        self::assertContains(self::paddedTablespaceName(), $names);
    }

    public function testCreateTablespaceGivesItTheOwnerThatIsGiven(): void
    {
        $connection = $this->connectionForTablespaces();
        $this->createTheUser();

        $connection->createTablespace(self::tablespace(self::tablespaceName(), owner: self::user()));

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::user(), (string)$tablespace->Owner);
    }

    public function testCreateTablespaceKeepsTheBlanksAroundTheOwner(): void
    {
        $connection = $this->connectionForTablespaces();
        $this->createThePaddedOwner($connection);

        $connection->createTablespace(self::tablespace(self::tablespaceName(), owner: self::paddedOwnerName()));

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::paddedOwnerName(), (string)$tablespace->Owner);
    }

    public function testCreateTablespaceWithoutAnOwnerGivesItToTheConnectedUser(): void
    {
        $connection = $this->connectionForTablespaces();

        $connection->createTablespace(self::tablespace(self::tablespaceName(), owner: ''));

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::queryValue($connection, 'SELECT current_user'), (string)$tablespace->Owner);
    }

    public function testUpdateTablespaceKeepsQuotesInTheNamesAndTheComment(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName()));

        $connection->updateTablespace(
            self::tablespace(self::renamedTablespaceName(), comment: self::COMMENT_WITH_QUOTES),
            self::tablespaceName(),
        );

        self::assertNull($connection->getTablespace(self::tablespaceName()));
        $tablespace = $connection->getTablespace(self::renamedTablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::COMMENT_WITH_QUOTES, (string)$tablespace->Comment);
    }

    public function testUpdateTablespaceKeepsTheBlanksAroundTheComment(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName()));

        $connection->updateTablespace(
            self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_BLANKS),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::COMMENT_WITH_BLANKS, (string)$tablespace->Comment);
    }

    #[TestWith([self::COMMENT_WITH_LF, self::COMMENT_AS_POSTED])]
    #[TestWith(["Line 1\rLine 2", self::COMMENT_AS_POSTED])]
    #[TestWith([self::COMMENT_AS_POSTED, self::COMMENT_WITH_LF])]
    public function testUpdateTablespaceKeepsTheLineBreaksOfAnUnchangedComment(
        string $storedComment,
        string $comment,
    ): void {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName(), comment: $storedComment));

        $connection->updateTablespace(
            self::tablespace(self::tablespaceName(), comment: $comment),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame($storedComment, (string)$tablespace->Comment);
    }

    public function testUpdateTablespaceThatRenamesItKeepsTheLineBreaksOfAnUnchangedComment(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_LF));

        $connection->updateTablespace(
            self::tablespace(self::renamedTablespaceName(), comment: self::COMMENT_AS_POSTED),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::renamedTablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::COMMENT_WITH_LF, (string)$tablespace->Comment);
    }

    public function testUpdateTablespaceStoresAnEditedCommentWithTheLineBreaksItIsGiven(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_LF));

        $connection->updateTablespace(
            self::tablespace(self::tablespaceName(), comment: "Line 1\r\nLine 3"),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame("Line 1\r\nLine 3", (string)$tablespace->Comment);
    }

    public function testUpdateTablespaceThatKeepsTheNameRunsNoRename(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName()));

        // PostgreSQL refuses to rename a tablespace to its own name, as the name is taken.
        $connection->updateTablespace(
            self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_QUOTES),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::COMMENT_WITH_QUOTES, (string)$tablespace->Comment);
    }

    public function testUpdateTablespaceGivesItTheOwnerThatIsGiven(): void
    {
        $connection = $this->connectionForTablespaces();
        $this->createTheUser();
        $connection->createTablespace(self::tablespace(self::tablespaceName()));

        $connection->updateTablespace(
            self::tablespace(self::tablespaceName(), owner: self::user()),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::user(), (string)$tablespace->Owner);
    }

    public function testUpdateTablespaceKeepsTheBlanksAroundTheOwner(): void
    {
        $connection = $this->connectionForTablespaces();
        $this->createThePaddedOwner($connection);
        $connection->createTablespace(self::tablespace(self::tablespaceName()));

        $connection->updateTablespace(
            self::tablespace(self::tablespaceName(), owner: self::paddedOwnerName()),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::paddedOwnerName(), (string)$tablespace->Owner);
    }

    public function testUpdateTablespaceChangesTheOwnerAfterTheChangesThatOnlyTheOwnerMayMake(): void
    {
        $connection = $this->connectionForTablespaces();
        $this->createTheUser();
        $this->letTheUserGiveWhatItOwnsToTheGroup();
        $connection->createTablespace(self::tablespace(self::tablespaceName(), owner: self::user()));

        self::logInAs(self::user(), self::USER_PASSWORD)->updateTablespace(
            self::tablespace(
                self::renamedTablespaceName(),
                comment: self::COMMENT_WITH_QUOTES,
                owner: self::groupName(),
            ),
            self::tablespaceName(),
        );

        $tablespace = $connection->getTablespace(self::renamedTablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::groupName(), (string)$tablespace->Owner);
        self::assertSame(self::COMMENT_WITH_QUOTES, (string)$tablespace->Comment);
    }

    public function testUpdateTablespaceCommitsWhatItChanged(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName()));

        $connection->updateTablespace(
            self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_QUOTES),
            self::tablespaceName(),
        );

        // Another connection sees only what was committed.
        $tablespace = self::connection()->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame(self::COMMENT_WITH_QUOTES, (string)$tablespace->Comment);
    }

    public function testUpdateTablespaceThatFailsUndoesWhatItChangedAndKeepsTheConnectionUsable(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName()));

        // The rename works, then the owner fails, as there is no such role.
        try {
            $connection->updateTablespace(
                self::tablespace(self::renamedTablespaceName(), owner: self::MISSING_ROLE),
                self::tablespaceName(),
            );
            self::fail('The tablespace got an owner that does not exist.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_UNDEFINED_OBJECT, $e->errorInfo[0] ?? null);
        }

        // An aborted transaction would refuse these queries.
        self::assertNotNull($connection->getTablespace(self::tablespaceName()));
        self::assertNull($connection->getTablespace(self::renamedTablespaceName()));
    }

    public function testUpdateTablespaceThatDoesNotExistLeavesTheErrorToPostgreSql(): void
    {
        $connection = $this->connectionForTablespaces();

        // The alter page shows the error of PostgreSQL, which names the tablespace.
        try {
            $connection->updateTablespace(self::tablespace(self::tablespaceName()), self::tablespaceName());
            self::fail('A tablespace that does not exist was altered.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_UNDEFINED_OBJECT, $e->errorInfo[0] ?? null);
        }
    }

    public function testSetCommentForTablespaceWithAnEmptyCommentRemovesTheComment(): void
    {
        $connection = $this->connectionForTablespaces();
        $connection->createTablespace(self::tablespace(self::tablespaceName(), comment: self::COMMENT_WITH_QUOTES));

        $connection->setCommentForTablespace(self::tablespaceName(), '');

        $tablespace = $connection->getTablespace(self::tablespaceName());
        self::assertNotNull($tablespace);
        self::assertSame('', (string)$tablespace->Comment);
    }

    public function testCreateTablespaceLeavesASingleQuoteInTheLocationToPostgreSql(): void
    {
        $exception = $this->exceptionOfCreatingTheTablespaceAt("/ppa_test_missing/it's");

        self::assertSame(self::SQLSTATE_INVALID_NAME, $exception->errorInfo[0] ?? null);
    }

    public function testCreateTablespaceLooksForTheLocationAsItIsGiven(): void
    {
        $location = '/ppa_test_missing/"quoted"';

        $exception = $this->exceptionOfCreatingTheTablespaceAt($location);

        self::assertSame(self::SQLSTATE_UNDEFINED_FILE, $exception->errorInfo[0] ?? null);
        // The message names the directory in every language.
        self::assertStringContainsString($location, $exception->getMessage());
    }

    public function testCreateRoleKeepsQuotesInTheNamesOfTheRolesItIsGiven(): void
    {
        $connection = $this->connectionForRoles();

        $connection->createRole(
            role: new Role(self::roleName()),
            password: '',
            memberOf: [self::groupName()],
            members: [self::memberName()],
            adminMembers: [self::adminMemberName()],
        );

        self::assertSame([self::groupName()], $connection->getMemberOf(self::roleName()));
        self::assertSame([self::memberName()], $connection->getMembers(self::roleName()));
        self::assertSame([self::adminMemberName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleKeepsQuotesInTheNamesOfTheRoles(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('CREATE ROLE ' . self::quoteIdentifier(self::roleName()) . ' NOCREATEDB');

        $connection->updateRole(
            role: new Role(self::roleName(), canCreateDb: true),
            newMemberOf: [self::groupName()],
            newMembers: [self::memberName()],
            newAdminMembers: [self::adminMemberName()],
        );

        $role = $connection->getRole(self::roleName());
        self::assertNotNull($role);
        self::assertTrue($role->CanCreateDb);
        // Seen from the group, which lists a member with the admin option among its admin members instead.
        self::assertSame([self::roleName()], $connection->getMembers(self::groupName()));
        self::assertSame([self::memberName()], $connection->getMembers(self::roleName()));
        self::assertSame([self::adminMemberName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testCreateRoleGivesItTheAttributesAndThePasswordThatAreGiven(): void
    {
        $connection = $this->connectionForRoles();
        $role = self::roleThatDiffersFromTheDefaults();

        // The form passes no roles as empty lists.
        $connection->createRole($role, self::ROLE_PASSWORD, memberOf: [], members: [], adminMembers: []);

        self::assertEquals($role, $connection->getRole(self::roleName()));
        $secret = self::passwordOfTheRole($connection);
        self::assertSame(self::scramSecretOfTheRolePassword($secret), $secret);
    }

    public function testCreateRoleHashesThePasswordWithMd5WhenTheServerDoes(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec("SET password_encryption = 'md5'");

        $connection->createRole(new Role(self::roleName()), self::ROLE_PASSWORD);

        self::assertSame(self::md5PasswordOfTheRole($connection), self::passwordOfTheRole($connection));
    }

    public function testCreateRoleHashesThePasswordWithTheIterationsThatTheServerSets(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('SET scram_iterations = 5000');

        $connection->createRole(new Role(self::roleName()), self::ROLE_PASSWORD);

        $secret = self::passwordOfTheRole($connection);
        self::assertIsString($secret);
        self::assertStringStartsWith('SCRAM-SHA-256$5000:', $secret);
    }

    public function testUpdateRoleGivesItTheAttributesAndThePasswordThatAreGiven(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('CREATE ROLE ' . self::quoteIdentifier(self::roleName()));
        $role = self::roleThatDiffersFromTheDefaults();

        $connection->updateRole($role, self::ROLE_PASSWORD);

        self::assertEquals($role, $connection->getRole(self::roleName()));
        $secret = self::passwordOfTheRole($connection);
        self::assertSame(self::scramSecretOfTheRolePassword($secret), $secret);
    }

    public function testUpdateRoleKeepsTheRolesThatAreGivenAgain(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithItsRoles($connection);

        $connection->updateRole(
            role: new Role(self::roleName()),
            newMemberOf: [self::groupName()],
            newMembers: [self::memberName()],
            newAdminMembers: [self::adminMemberName()],
        );

        self::assertSame([self::groupName()], $connection->getMemberOf(self::roleName()));
        self::assertSame([self::memberName()], $connection->getMembers(self::roleName()));
        self::assertSame([self::adminMemberName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleRemovesTheRolesThatAreNotGivenAnyMore(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithItsRoles($connection);

        $connection->updateRole(new Role(self::roleName()));

        self::assertSame([], $connection->getMemberOf(self::roleName()));
        self::assertSame([], $connection->getMembers(self::roleName()));
        self::assertSame([], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleRemovesTheMembershipsThatAnotherRoleGranted(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);

        // Without the admin option of the grantor, its grants would go with it.
        $connection->updateRole(role: new Role(self::roleName()), newAdminMembers: [self::grantorName()]);

        self::assertSame([], $connection->getMemberOf(self::roleName()));
        self::assertSame([], $connection->getMembers(self::roleName()));
        self::assertSame([self::grantorName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleRemovesTheMembershipsThatSeveralRolesGranted(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);
        $role = self::quoteIdentifier(self::roleName());
        $connection->exec('GRANT ' . self::quoteIdentifier(self::groupName()) . " TO {$role}");
        $connection->exec("GRANT {$role} TO " . self::quoteIdentifier(self::memberName()));
        $connection->exec("GRANT {$role} TO " . self::quoteIdentifier(self::adminMemberName()) . ' WITH ADMIN OPTION');

        $connection->updateRole(role: new Role(self::roleName()), newAdminMembers: [self::grantorName()]);

        self::assertSame([], $connection->getMemberOf(self::roleName()));
        self::assertSame([], $connection->getMembers(self::roleName()));
        self::assertSame([self::grantorName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleRemovesAMemberWithAndWithoutTheAdminOption(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);
        // Since PostgreSQL 16, this is a second grant, and the role is a member with and without the admin option.
        $role = self::quoteIdentifier(self::roleName());
        $connection->exec("GRANT {$role} TO " . self::quoteIdentifier(self::adminMemberName()));

        $connection->updateRole(role: new Role(self::roleName()), newAdminMembers: [self::grantorName()]);

        self::assertSame([], $connection->getMembers(self::roleName()));
        self::assertSame([self::grantorName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleThatRemovesAMemberKeepsItsGrantWithTheAdminOption(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);
        // Since PostgreSQL 16, this is a second grant, and the role is a member with and without the admin option.
        $role = self::quoteIdentifier(self::roleName());
        $connection->exec("GRANT {$role} TO " . self::quoteIdentifier(self::adminMemberName()));

        $connection->updateRole(
            role: new Role(self::roleName()),
            newAdminMembers: [self::adminMemberName(), self::grantorName()],
        );

        self::assertSame([], $connection->getMembers(self::roleName()));
        self::assertSame(
            [self::adminMemberName(), self::grantorName()],
            $connection->getMembers(self::roleName(), onlyAdminMembers: true),
        );
        // If it was granted again, it would be from the administrator, and the grants that depend on it would be gone.
        self::assertSame(self::grantorName(), self::grantorOf($connection, self::adminMemberName()));
    }

    public function testUpdateRoleKeepsTheGrantOfAnotherRoleToAMemberThatIsGivenAgain(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);

        $connection->updateRole(
            role: new Role(self::roleName()),
            newMembers: [self::memberName()],
            newAdminMembers: [self::adminMemberName(), self::grantorName()],
        );

        self::assertSame([self::memberName()], $connection->getMembers(self::roleName()));
        // A new grant would be from the administrator, without the options of this one.
        self::assertSame(self::grantorName(), self::grantorOf($connection, self::memberName()));
    }

    public function testUpdateRoleThatRemovesAnAdminMemberKeepsTheRolesThatItGranted(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);

        $connection->updateRole(
            role: new Role(self::roleName()),
            newMembers: [self::memberName()],
            newAdminMembers: [self::adminMemberName()],
        );

        self::assertSame([self::memberName()], $connection->getMembers(self::roleName()));
        self::assertSame([self::adminMemberName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleThatMakesAnAdminMemberAPlainOneKeepsTheRolesThatItGranted(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);

        $connection->updateRole(
            role: new Role(self::roleName()),
            newMembers: [self::grantorName(), self::memberName()],
            newAdminMembers: [self::adminMemberName()],
        );

        self::assertSame([self::grantorName(), self::memberName()], $connection->getMembers(self::roleName()));
        self::assertSame([self::adminMemberName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleThatMakesAnAdminMemberAPlainOneTakesTheAdminOptionOfAllItsGrants(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);
        $role = self::quoteIdentifier(self::roleName());
        $connection->exec("GRANT {$role} TO " . self::quoteIdentifier(self::adminMemberName()) . ' WITH ADMIN OPTION');

        $connection->updateRole(
            role: new Role(self::roleName()),
            newMembers: [self::adminMemberName()],
            newAdminMembers: [self::grantorName()],
        );

        // Since PostgreSQL 16, it is listed once for each grant.
        self::assertSame([self::adminMemberName()], array_unique($connection->getMembers(self::roleName())));
        self::assertSame([self::grantorName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
    }

    public function testUpdateRoleThatMakesAnAdminMemberAPlainOneGivesItNoOtherPrivileges(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);
        $connection->exec(
            'GRANT ' . self::quoteIdentifier(self::roleName()) . ' TO ' . self::quoteIdentifier(self::adminMemberName())
                . ' WITH INHERIT FALSE, SET FALSE GRANTED BY ' . self::quoteIdentifier(self::grantorName()),
        );

        $connection->updateRole(
            role: new Role(self::roleName()),
            newMembers: [self::adminMemberName()],
            newAdminMembers: [self::grantorName()],
        );

        // It would be listed twice with a second grant.
        self::assertSame([self::adminMemberName()], $connection->getMembers(self::roleName()));
        self::assertSame([self::grantorName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));

        self::assertFalse(self::hasTheRolePrivilege($connection, self::adminMemberName(), 'USAGE'));
        self::assertFalse(self::hasTheRolePrivilege($connection, self::adminMemberName(), 'SET'));
    }

    public function testUpdateRoleThatRemovesAnAdminMemberKeepsTheOptionsOfTheGrantsThatItMade(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);
        $role = self::quoteIdentifier(self::roleName());
        $grantedBy = 'GRANTED BY ' . self::quoteIdentifier(self::grantorName());
        $connection->exec(
            "GRANT {$role} TO " . self::quoteIdentifier(self::memberName())
                . " WITH INHERIT FALSE, SET TRUE {$grantedBy}",
        );
        $connection->exec(
            "GRANT {$role} TO " . self::quoteIdentifier(self::adminMemberName())
                . " WITH INHERIT TRUE, SET FALSE {$grantedBy}",
        );

        $connection->updateRole(
            role: new Role(self::roleName()),
            newMembers: [self::memberName()],
            newAdminMembers: [self::adminMemberName()],
        );

        self::assertSame([self::memberName()], $connection->getMembers(self::roleName()));
        self::assertSame([self::adminMemberName()], $connection->getMembers(self::roleName(), onlyAdminMembers: true));
        self::assertFalse(self::hasTheRolePrivilege($connection, self::memberName(), 'USAGE'));
        self::assertTrue(self::hasTheRolePrivilege($connection, self::memberName(), 'SET'));
        self::assertTrue(self::hasTheRolePrivilege($connection, self::adminMemberName(), 'USAGE'));
        self::assertFalse(self::hasTheRolePrivilege($connection, self::adminMemberName(), 'SET'));
    }

    public function testUpdateRoleThatMakesAMemberAnAdminMemberKeepsWhatItsGrantsAllowTogether(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithTheGrantsOfAnotherRole($connection);
        $role = self::quoteIdentifier(self::roleName());
        $member = self::quoteIdentifier(self::memberName());
        $grantor = self::quoteIdentifier(self::grantorName());
        $connection->exec("GRANT {$role} TO {$member} WITH INHERIT TRUE, SET FALSE");
        $connection->exec("GRANT {$role} TO {$member} WITH INHERIT FALSE, SET FALSE GRANTED BY {$grantor}");

        $connection->updateRole(
            role: new Role(self::roleName()),
            newAdminMembers: [self::memberName(), self::grantorName()],
        );

        self::assertSame(
            [self::grantorName(), self::memberName()],
            $connection->getMembers(self::roleName(), onlyAdminMembers: true),
        );
        self::assertTrue(self::hasTheRolePrivilege($connection, self::memberName(), 'USAGE'));
        self::assertFalse(self::hasTheRolePrivilege($connection, self::memberName(), 'SET'));
    }

    public function testUpdateRoleDoesNotRemoveTheRolesThatItAddedToAGroup(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleAsAdminMemberOfTheGroup($connection);
        self::grantTheGroupByTheRole($connection, self::memberName());

        try {
            $connection->updateRole(new Role(self::roleName(), canCreateDb: true));
            self::fail('The role left the group without the member that it added.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_DEPENDENT_GRANTS, $e->errorInfo[0] ?? null);
        }

        self::assertFalse($connection->getRole(self::roleName())?->CanCreateDb);
        self::assertSame([self::memberName()], $connection->getMembers(self::groupName()));
        self::assertSame([self::roleName()], $connection->getMembers(self::groupName(), onlyAdminMembers: true));
    }

    /**
     * PostgreSQL does this for a role that creates another one, when createrole_self_grant is set.
     */
    public function testUpdateRoleRemovesAMembershipThatTheRoleAlsoGrantedToItself(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleAsAdminMemberOfTheGroup($connection);
        self::grantTheGroupByTheRole($connection, self::roleName());

        $connection->updateRole(new Role(self::roleName()));

        self::assertSame([], $connection->getMemberOf(self::roleName()));
    }

    public function testGetMembershipsReadsTheRolesInBothDirections(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithItsRoles($connection);

        self::assertEquals(
            new Memberships(
                memberOf: [self::groupName()],
                members: [self::memberName()],
                adminMembers: [self::adminMemberName()],
            ),
            $connection->getMemberships(self::roleName()),
        );
    }

    public function testGetMembershipsIsEmptyForARoleThatDoesNotExist(): void
    {
        self::assertEquals(new Memberships(), self::connection()->getMemberships(self::MISSING_ROLE));
    }

    public function testUpdateRoleCommitsWhatItChanged(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('CREATE ROLE ' . self::quoteIdentifier(self::roleName()));

        $connection->updateRole(
            role: new Role(self::roleName(), canCreateDb: true),
            newMemberOf: [self::groupName()],
        );

        // Another connection sees only what was committed.
        $administrator = self::connection();
        $role = $administrator->getRole(self::roleName());
        self::assertNotNull($role);
        self::assertTrue($role->CanCreateDb);
        self::assertSame([self::groupName()], $administrator->getMemberOf(self::roleName()));
    }

    public function testUpdateRoleThatFailsUndoesWhatItChangedAndKeepsTheConnectionUsable(): void
    {
        $connection = $this->connectionForRoles();
        self::createTheRoleWithItsRoles($connection);

        // The attributes change and the group is revoked, then the grant fails, as there is no such role.
        try {
            $connection->updateRole(
                role: new Role(self::roleName(), canCreateDb: true),
                newMembers: [self::MISSING_ROLE],
            );
            self::fail('The role got a member that does not exist.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_UNDEFINED_OBJECT, $e->errorInfo[0] ?? null);
        }

        // An aborted transaction would refuse these queries.
        $role = $connection->getRole(self::roleName());
        self::assertNotNull($role);
        self::assertFalse($role->CanCreateDb);
        self::assertSame([self::groupName()], $connection->getMemberOf(self::roleName()));
    }

    public function testChangePasswordLetsARoleThatIsNoSuperuserChangeItsOwnPassword(): void
    {
        $administrator = $this->connectionForRoles();
        $administrator->exec(
            'CREATE ROLE ' . self::quoteIdentifier(self::roleName()) . " LOGIN PASSWORD '" . self::USER_PASSWORD . "'",
        );
        $connection = self::logInAs(self::roleName(), self::USER_PASSWORD);
        $connection->exec("SET password_encryption = 'scram-sha-256'");

        // PostgreSQL refuses updateRole() to it, as that sets NOSUPERUSER.
        $connection->changePassword(self::roleName(), self::ROLE_PASSWORD);

        $secret = self::passwordOfTheRole($administrator);
        self::assertSame(self::scramSecretOfTheRolePassword($secret), $secret);
    }

    public function testChangePasswordChangesNothingButThePassword(): void
    {
        $connection = $this->connectionForRoles();
        $role = self::roleThatDiffersFromTheDefaults();
        $connection->createRole($role, '');

        $connection->changePassword(self::roleName(), self::ROLE_PASSWORD);

        self::assertEquals($role, $connection->getRole(self::roleName()));
    }

    public function testChangePasswordHashesThePasswordWithMd5WhenTheServerDoes(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('CREATE ROLE ' . self::quoteIdentifier(self::roleName()));
        $connection->exec("SET password_encryption = 'md5'");

        $connection->changePassword(self::roleName(), self::ROLE_PASSWORD);

        // The MD5 hash takes the name of the role, which has quotes.
        self::assertSame(self::md5PasswordOfTheRole($connection), self::passwordOfTheRole($connection));
    }

    #[TestWith(['ISO, DMY'])]
    #[TestWith(['SQL, DMY'])]
    #[TestWith(['SQL, MDY'])]
    #[TestWith(['Postgres, DMY'])]
    #[TestWith(['German, DMY'])]
    public function testARoleKeepsItsExpiryWithEveryDateStyle(string $dateStyle): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('CREATE ROLE ' . self::quoteIdentifier(self::roleName()));
        $connection->exec("SET datestyle = {$dateStyle}; SET timezone = 'Europe/Berlin'");
        $expiries = [
            // The day and the month could be mixed up.
            '2031-12-05T04:05:06.123456+01:00',
            '2031-12-31T23:59:59+01:00',
            '12000-01-02T03:04:00+01:00',
            // Before the time zones, with the local time of Berlin.
            '0044-03-15T00:00:00+00:53:28 BC',
            '-infinity',
        ];

        foreach ($expiries as $expiry) {
            $role = new Role(self::roleName(), expires: new Expiry($expiry));

            $connection->updateRole($role);

            self::assertEquals($role, $connection->getRole(self::roleName()));
            self::assertContainsEquals($role, $connection->getRoles());
        }
    }

    public function testUpdateRoleWithoutAnExpiryLetsThePasswordNeverExpire(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('CREATE ROLE ' . self::quoteIdentifier(self::roleName()) . " VALID UNTIL '-infinity'");

        $connection->updateRole(new Role(self::roleName()));

        $role = $connection->getRole(self::roleName());
        self::assertNotNull($role);
        self::assertNull($role->Expires);
    }

    public function testCreateRoleLetsPostgreSqlRefuseAnExpiryThatIsNoDate(): void
    {
        $connection = $this->connectionForRoles();

        try {
            // It would create a superuser if the quote ended the date.
            $connection->createRole(new Role(self::roleName(), expires: new Expiry("infinity' SUPERUSER --")), '');
            self::fail('The role got an expiry that is no date.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_INVALID_DATE, $e->errorInfo[0] ?? null);
        }

        self::assertNull($connection->getRole(self::roleName()));
    }

    public function testUpdateRoleLetsPostgreSqlRefuseAnExpiryThatIsNoDate(): void
    {
        $connection = $this->connectionForRoles();
        $connection->exec('CREATE ROLE ' . self::quoteIdentifier(self::roleName()));

        try {
            // It would make the role a superuser if the quote ended the date.
            $connection->updateRole(new Role(self::roleName(), expires: new Expiry("infinity' SUPERUSER --")));
            self::fail('The role got an expiry that is no date.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_INVALID_DATE, $e->errorInfo[0] ?? null);
        }

        self::assertEquals(new Role(self::roleName()), $connection->getRole(self::roleName()));
    }

    public function testGetRoleNamesListsTheRolesSortedByName(): void
    {
        $connection = self::connection();
        $roleNames = [TestEnvironment::perThread('ppa_test_role_b'), TestEnvironment::perThread('ppa_test_role_a')];
        // Removes the roles as well.
        $connection->beginTransaction();

        try {
            foreach ($roleNames as $roleName) {
                $connection->exec("CREATE ROLE \"{$roleName}\"");
            }

            $names = $connection->getRoleNames();
        } finally {
            $connection->rollBack();
        }

        foreach ($roleNames as $roleName) {
            self::assertContains($roleName, $names);
        }

        $sortedNames = $names;
        // Like PostgreSQL sorts a name, by its bytes.
        sort($sortedNames, SORT_STRING);
        self::assertSame($sortedNames, $names);
    }

    public function testGetRolesLeavesOutTheRoleThatIsGiven(): void
    {
        $connection = $this->connectionForRoles();

        $rolenames = array_map(static fn (Role $role): string => $role->Name, $connection->getRoles(self::groupName()));

        self::assertNotContains(self::groupName(), $rolenames);
        self::assertContains(self::memberName(), $rolenames);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Config reads the configuration file again.
        (new \ReflectionProperty(Config::class, 'conf'))->setValue(null, null);

        if (!is_null($this->administrator)) {
            self::dropTheUser($this->administrator);
        }

        // A failed statement can leave the connection of the test in an aborted transaction, so a new one drops them.
        if ($this->createsTablespaces) {
            self::dropTheTablespaces(self::connection());
        }

        if ($this->createsRoles) {
            self::dropTheRoles(self::connection());
        }

        $this->nameZero?->release();
        // NameZero connects with the login of the session.
        $_SESSION = [];
    }

    /**
     * A role that is no superuser, so owned_only applies to it.
     */
    private function createTheUser(): void
    {
        $administrator = self::connection();
        $this->administrator = $administrator;

        // Removes what an aborted run of this thread left behind.
        self::dropTheUser($administrator);

        $administrator->exec('CREATE ROLE "' . self::user() . '" LOGIN PASSWORD \'' . self::USER_PASSWORD . '\'');
    }

    /**
     * Without the privileges of the group, which the user does not inherit, it can no longer alter what it gave away.
     * PostgreSQL asks for CREATEDB when a user renames a database or changes its owner.
     */
    private function letTheUserGiveWhatItOwnsToTheGroup(): void
    {
        self::assertNotNull($this->administrator, 'Create the user first.');

        $this->createsRoles = true;
        $quotedGroup = self::quoteIdentifier(self::groupName());
        $quotedUser = self::quoteIdentifier(self::user());

        // Removes what an aborted run of this thread left behind.
        $this->administrator->exec("DROP ROLE IF EXISTS {$quotedGroup}");
        $this->administrator->exec("CREATE ROLE {$quotedGroup}");
        // Before the GRANT, as a membership keeps the INHERIT that the user has at that time.
        $this->administrator->exec("ALTER ROLE {$quotedUser} NOINHERIT CREATEDB");
        $this->administrator->exec("GRANT {$quotedGroup} TO {$quotedUser}");
    }

    /**
     * Every dropped database forces a checkpoint, which the parallel threads of Infection wait for in turn, so the
     * tests create as few databases as they can.
     */
    private function createADatabaseOfTheUser(string $comment = self::COMMENT_OF_THE_DATABASE): void
    {
        self::assertNotNull($this->administrator, 'Create the user first.');

        $database = self::databaseOfTheUser();
        // template1 cannot be copied while another test is connected to it, template0 takes no connections.
        // The servers differ in their locale, so the database gets its own.
        $this->administrator->exec(
            'CREATE DATABASE "' . $database . '" OWNER "' . self::user() . '" TEMPLATE template0'
                . " ENCODING 'UTF8' LOCALE_PROVIDER libc LOCALE 'C'",
        );
        $this->administrator->exec(
            'COMMENT ON DATABASE "' . $database . '" IS ' . $this->administrator->quote($comment),
        );
    }

    private function sizeOfTheDatabaseOfTheUser(): int
    {
        self::assertNotNull($this->administrator, 'Create the user first.');

        $size = self::queryValue(
            $this->administrator,
            "SELECT pg_database_size('" . self::databaseOfTheUser() . "')",
        );

        self::assertIsInt($size);

        return $size;
    }

    private function makeTheDatabaseOfTheUserATemplate(): void
    {
        self::assertNotNull($this->administrator, 'Create the user first.');

        $this->administrator->exec('ALTER DATABASE "' . self::databaseOfTheUser() . '" IS_TEMPLATE true');
    }

    /**
     * A tablespace needs an empty directory on the database server, unless it is an in-place tablespace, which
     * PostgreSQL keeps in its data directory. The tests use those, which takes PostgreSQL 15 or later.
     */
    private function connectionForTablespaces(): PhpPgAdminConnection
    {
        $connection = self::connection();
        $this->createsTablespaces = true;

        // Removes what an aborted run of this thread left behind.
        self::dropTheTablespaces($connection);

        $connection->exec('SET allow_in_place_tablespaces = true');

        return $connection;
    }

    /**
     * Comes after connectionForTablespaces(), as a role cannot be dropped while it owns a tablespace that an aborted
     * run of this thread left behind.
     */
    private function createThePaddedOwner(PhpPgAdminConnection $connection): void
    {
        $this->createsRoles = true;
        $quotedName = self::quoteIdentifier(self::paddedOwnerName());

        // Removes what an aborted run of this thread left behind.
        $connection->exec("DROP ROLE IF EXISTS {$quotedName}");
        $connection->exec("CREATE ROLE {$quotedName}");
    }

    private function createThePaddedUser(): void
    {
        $this->createsRoles = true;
        $administrator = self::connection();
        $quotedName = self::quoteIdentifier(self::paddedUserName());

        // Removes what an aborted run of this thread left behind.
        $administrator->exec("DROP ROLE IF EXISTS {$quotedName}");
        $administrator->exec("CREATE ROLE {$quotedName} LOGIN PASSWORD '" . self::USER_PASSWORD . "'");
    }

    private function exceptionOfCreatingTheTablespaceAt(string $location): \PDOException
    {
        $connection = $this->connectionForTablespaces();

        try {
            $connection->createTablespace(self::tablespace(self::tablespaceName(), location: $location));
        } catch (\PDOException $e) {
            return $e;
        }

        self::fail("The tablespace was created at {$location}.");
    }

    /**
     * Creates the roles that the role of the tests is given, which are dropped again after the test.
     */
    private function connectionForRoles(): PhpPgAdminConnection
    {
        $connection = self::connection();
        $this->createsRoles = true;

        // Removes what an aborted run of this thread left behind.
        self::dropTheRoles($connection);

        foreach ([self::groupName(), self::memberName(), self::adminMemberName()] as $name) {
            $connection->exec('CREATE ROLE ' . self::quoteIdentifier($name));
        }

        // The default since PostgreSQL 14, but a server can still be set to MD5.
        $connection->exec("SET password_encryption = 'scram-sha-256'");

        return $connection;
    }

    private static function connection(?string $database = null, string $defaultDb = 'postgres'): PhpPgAdminConnection
    {
        $serverSession = self::serverSession(
            TestEnvironment::getEnvVar('PHPPGADMIN_TEST_SERVER_USERNAME') ?? 'postgres',
            TestEnvironment::getEnvVar('PHPPGADMIN_TEST_SERVER_PASSWORD') ?? '',
            $defaultDb,
        );

        $connection = is_null($database)
            ? PhpPgAdminConnection::createFromServerSession($serverSession)
            : PhpPgAdminConnection::createFromServerSession($serverSession, $database);

        self::assertNotNull($connection);

        return $connection;
    }

    /**
     * The quote shows that getDatabases() keeps the name of the user out of its SQL.
     */
    private static function user(): string
    {
        return TestEnvironment::perThread("ppa_test_o'user");
    }

    private static function databaseOfTheUser(): string
    {
        return TestEnvironment::perThread('ppa_test_user_database');
    }

    private static function renamedDatabaseOfTheUser(): string
    {
        return TestEnvironment::perThread('ppa_test_renamed_database');
    }

    private static function dropTheUser(PhpPgAdminConnection $administrator): void
    {
        // The user cannot be dropped while it owns a tablespace.
        self::dropTheTablespaces($administrator);

        $database = self::databaseOfTheUser();
        $isTemplate = self::queryValue(
            $administrator,
            "SELECT datistemplate FROM pg_database WHERE datname = '{$database}'",
        );

        // A template cannot be dropped.
        if ($isTemplate === true) {
            $administrator->exec('ALTER DATABASE "' . $database . '" IS_TEMPLATE false');
        }

        $administrator->exec('DROP DATABASE IF EXISTS "' . $database . '"');
        // The user cannot be dropped either while it owns a renamed database.
        $administrator->exec('DROP DATABASE IF EXISTS "' . self::renamedDatabaseOfTheUser() . '"');
        $administrator->exec('DROP ROLE IF EXISTS "' . self::user() . '"');
    }

    private static function tablespaceName(): string
    {
        return TestEnvironment::perThread('ppa_test_"tablespace"');
    }

    private static function renamedTablespaceName(): string
    {
        return TestEnvironment::perThread('ppa_test_"renamed"');
    }

    /**
     * PostgreSQL keeps blanks around a quoted name.
     */
    private static function paddedTablespaceName(): string
    {
        return ' ' . TestEnvironment::perThread('ppa_test_"padded"') . ' ';
    }

    /**
     * An empty location makes an in-place tablespace. Unless another owner is given, the user of the tests owns it.
     * An empty owner names none.
     */
    private static function tablespace(
        string $name,
        string $location = '',
        string $comment = '',
        ?string $owner = null,
    ): Tablespace {
        return new Tablespace(
            name: new TablespaceName($name),
            owner: new Owner($owner ?? TestEnvironment::getEnvVar('PHPPGADMIN_TEST_SERVER_USERNAME') ?? 'postgres'),
            location: new Location($location),
            comment: new Comment($comment),
        );
    }

    private static function dropTheTablespaces(PhpPgAdminConnection $administrator): void
    {
        foreach ([self::tablespaceName(), self::renamedTablespaceName(), self::paddedTablespaceName()] as $name) {
            $administrator->exec('DROP TABLESPACE IF EXISTS "' . str_replace('"', '""', $name) . '"');
        }
    }

    /**
     * A role belongs to no database, so the tests create roles without the checkpoint that a dropped database forces.
     */
    private static function roleName(): string
    {
        return TestEnvironment::perThread('ppa_test_"role"');
    }

    private static function groupName(): string
    {
        return TestEnvironment::perThread('ppa_test_"group"');
    }

    private static function memberName(): string
    {
        return TestEnvironment::perThread('ppa_test_"member"');
    }

    private static function adminMemberName(): string
    {
        return TestEnvironment::perThread('ppa_test_"admin"');
    }

    private static function grantorName(): string
    {
        return TestEnvironment::perThread('ppa_test_"grantor"');
    }

    /**
     * PostgreSQL keeps blanks around a quoted role name.
     */
    private static function paddedOwnerName(): string
    {
        return ' ' . TestEnvironment::perThread('ppa_test_"owner"') . ' ';
    }

    /**
     * PostgreSQL keeps blanks around a quoted role name.
     */
    private static function paddedUserName(): string
    {
        return ' ' . TestEnvironment::perThread('ppa_test_"login"') . ' ';
    }

    /**
     * Every attribute differs from the defaults of PostgreSQL, but the role is no superuser.
     */
    private static function roleThatDiffersFromTheDefaults(): Role
    {
        return new Role(
            name: self::roleName(),
            canCreateDb: true,
            canCreateRole: true,
            canInheritRights: false,
            canLogin: true,
            connectionLimit: 3,
            expires: new Expiry('-infinity'),
        );
    }

    private static function createTheRoleWithItsRoles(PhpPgAdminConnection $administrator): void
    {
        $administrator->exec(
            'CREATE ROLE ' . self::quoteIdentifier(self::roleName())
                . ' IN ROLE ' . self::quoteIdentifier(self::groupName())
                . ' ROLE ' . self::quoteIdentifier(self::memberName())
                . ' ADMIN ' . self::quoteIdentifier(self::adminMemberName()),
        );
    }

    /**
     * Like createTheRoleWithItsRoles(), but the roles are granted by another one, which needs the admin option for it.
     */
    private static function createTheRoleWithTheGrantsOfAnotherRole(PhpPgAdminConnection $administrator): void
    {
        $role = self::quoteIdentifier(self::roleName());
        $group = self::quoteIdentifier(self::groupName());
        $member = self::quoteIdentifier(self::memberName());
        $adminMember = self::quoteIdentifier(self::adminMemberName());
        $grantor = self::quoteIdentifier(self::grantorName());

        $administrator->exec(
            "CREATE ROLE {$grantor};
            CREATE ROLE {$role} ADMIN {$grantor};
            GRANT {$group} TO {$grantor} WITH ADMIN OPTION;
            GRANT {$group} TO {$role} GRANTED BY {$grantor};
            GRANT {$role} TO {$member} GRANTED BY {$grantor};
            GRANT {$role} TO {$adminMember} WITH ADMIN OPTION GRANTED BY {$grantor}",
        );
    }

    /**
     * The role that granted the role of the tests to the member, which has no more than one grant of it.
     */
    private static function grantorOf(PhpPgAdminConnection $administrator, string $member): mixed
    {
        return self::queryValue(
            $administrator,
            'SELECT pg_get_userbyid(a.grantor)
            FROM pg_catalog.pg_auth_members a
                JOIN pg_catalog.pg_roles r ON r.oid = a.roleid
                JOIN pg_catalog.pg_roles m ON m.oid = a.member
            WHERE r.rolname = ' . $administrator->quote(self::roleName())
                . ' AND m.rolname = ' . $administrator->quote($member),
        );
    }

    /**
     * @param 'SET'|'USAGE' $privilege USAGE for the privileges that the member inherits, SET for the use of SET ROLE.
     */
    private static function hasTheRolePrivilege(
        PhpPgAdminConnection $administrator,
        string $member,
        string $privilege,
    ): mixed {
        return self::queryValue(
            $administrator,
            'SELECT pg_has_role(' . $administrator->quote($member) . ', '
                . $administrator->quote(self::roleName()) . ", '{$privilege}')",
        );
    }

    private static function createTheRoleAsAdminMemberOfTheGroup(PhpPgAdminConnection $administrator): void
    {
        $role = self::quoteIdentifier(self::roleName());

        $administrator->exec(
            "CREATE ROLE {$role};
            GRANT " . self::quoteIdentifier(self::groupName()) . " TO {$role} WITH ADMIN OPTION",
        );
    }

    private static function grantTheGroupByTheRole(PhpPgAdminConnection $administrator, string $member): void
    {
        $administrator->exec(
            'GRANT ' . self::quoteIdentifier(self::groupName()) . ' TO ' . self::quoteIdentifier($member)
                . ' GRANTED BY ' . self::quoteIdentifier(self::roleName()),
        );
    }

    /**
     * PostgreSQL stores a password that it gets as an MD5 hash as it is.
     * The hash that is expected is built with the md5() of PostgreSQL.
     */
    private static function md5PasswordOfTheRole(PhpPgAdminConnection $administrator): mixed
    {
        return self::queryValue(
            $administrator,
            "SELECT 'md5' || md5(" . $administrator->quote(self::ROLE_PASSWORD . self::roleName()) . ')',
        );
    }

    /**
     * The SCRAM-SHA-256 secret that ROLE_PASSWORD gives with the salt and the iterations of the stored secret, as each
     * secret gets a random salt.
     */
    private static function scramSecretOfTheRolePassword(mixed $storedSecret): string
    {
        self::assertIsString($storedSecret);

        if (preg_match('/^SCRAM-SHA-256\$(\d+):([^$]+)\$/', $storedSecret, $matches) !== 1) {
            self::fail("The role has no SCRAM-SHA-256 secret, but {$storedSecret}.");
        }

        return ScramSha256::secret(self::ROLE_PASSWORD, (int)$matches[1], (string)base64_decode($matches[2], true));
    }

    private static function passwordOfTheRole(PhpPgAdminConnection $administrator): mixed
    {
        return self::queryValue(
            $administrator,
            'SELECT rolpassword FROM pg_catalog.pg_authid WHERE rolname = ' . $administrator->quote(self::roleName()),
        );
    }

    private static function dropTheRoles(PhpPgAdminConnection $administrator): void
    {
        $names = [
            // PostgreSQL drops no role whose grants are still there. Those of the role go with the group, and those of
            // the grantor with the roles before it.
            self::groupName(),
            self::roleName(),
            self::memberName(),
            self::adminMemberName(),
            self::paddedOwnerName(),
            self::paddedUserName(),
            self::grantorName(),
        ];

        foreach ($names as $name) {
            $administrator->exec('DROP ROLE IF EXISTS ' . self::quoteIdentifier($name));
        }
    }

    private static function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Config reads the configuration file only once, so this changes what it read.
     */
    private static function turnOn(string $setting): void
    {
        $conf = new \ReflectionProperty(Config::class, 'conf');
        // Reads the configuration file.
        Config::ownedOnly();
        $configuration = $conf->getValue();
        self::assertIsArray($configuration);
        $conf->setValue(null, [$setting => true] + $configuration);
    }

    private static function logInAs(string $username, string $password): PhpPgAdminConnection
    {
        $connection = PhpPgAdminConnection::createFromServerSession(self::serverSession($username, $password));

        self::assertNotNull($connection);

        return $connection;
    }

    /**
     * By default for postgres, so the tests do not leave anything in template1, which new databases copy.
     */
    private static function serverSession(
        string $username,
        string $password,
        string $defaultDb = 'postgres',
    ): ServerSession {
        return new ServerSession(
            username: new Username($username),
            password: new Password($password),
            name: new Name(TestEnvironment::RUNNING_SERVER_DESC),
            host: new Host(
                TestEnvironment::getEnvVar('PHPPGADMIN_TEST_SERVER_HOSTNAME')
                    ?? TestEnvironment::RUNNING_SERVER_DEFAULT_HOST,
            ),
            port: new Port(TestEnvironment::RUNNING_SERVER_PORT),
            defaultDb: new DatabaseName($defaultDb),
        );
    }

    private static function currentDatabase(PhpPgAdminConnection $connection): mixed
    {
        return self::queryValue($connection, 'SELECT current_database()');
    }

    /**
     * @param array<\PhpPgAdmin\DDD\ValueObjects\Language> $languages
     * @return array<string, \PhpPgAdmin\DDD\ValueObjects\Language>
     */
    private static function languagesByName(array $languages): array
    {
        $languagesByName = [];

        foreach ($languages as $language) {
            $languagesByName[$language->Name] = $language;
        }

        return $languagesByName;
    }

    private static function configuredServer(string $description): Server
    {
        foreach (Config::getServers() as $server) {
            if ((string)$server->Name === $description) {
                return $server;
            }
        }

        self::fail("No server \"{$description}\" in the test configuration.");
    }

    /**
     * Without a user, the login data of the superuser that runs the tests. Without a database, the default one of the
     * server.
     */
    private static function loginDataIsValid(
        Server $server,
        ?string $user = null,
        string $password = '',
        ?string $database = null,
    ): bool {
        if (is_null($user)) {
            $user = TestEnvironment::getEnvVar('PHPPGADMIN_TEST_SERVER_USERNAME') ?? 'postgres';
            $password = TestEnvironment::getEnvVar('PHPPGADMIN_TEST_SERVER_PASSWORD') ?? '';
        }

        return PhpPgAdminConnection::loginDataIsValid(
            host: (string)$server->Host,
            port: $server->Port->Value,
            sslmode: $server->SslMode,
            user: $user,
            password: $password,
            database: $database ?? (string)$server->DefaultDb,
        );
    }

    private static function queryValue(PhpPgAdminConnection $connection, string $sql): mixed
    {
        $statement = $connection->query($sql);

        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }
}
