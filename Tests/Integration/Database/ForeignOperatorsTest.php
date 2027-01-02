<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use PhpPgAdmin\Config;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\{Role, Routine};
use PhpPgAdmin\DDD\ValueObjects\Routine\{Implementation, Options, Signature};
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{RunningServer, TestEnvironment};

/**
 * PostgreSQL prefers an operator for exactly the types of the operands to one of its own that needs a conversion, in
 * any schema that it searches. So whoever may create in such a schema could run code with the privileges of the user of
 * phpPgAdmin. The schema of these tests has such operators, which fail when a query calls one.
 */
#[CoversClass(PhpPgAdminConnection::class)]
final class ForeignOperatorsTest extends TestCase
{
    /**
     * PostgreSQL searches pg_catalog first, unless the search path has it at another place.
     */
    private const DEFAULT_SEARCH_PATH = 'public';

    /**
     * With the schema of a routine before it, the operators there come before those of PostgreSQL, whatever types they
     * are for.
     */
    private const SEARCH_PATH_WITH_PG_CATALOG = 'pg_catalog, public';

    private const DATABASE = 'postgres';

    private const TABLESPACE = 'pg_default';

    /**
     * Every server has this role, and it is a member of the other one.
     */
    private const ROLE = 'pg_monitor';

    private const ROLE_WITH_MEMBERS = 'pg_read_all_settings';

    private PhpPgAdminConnection $connection;

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testChangePasswordCallsNoOperatorOrFunctionOfAnotherSchema(string $searchPath): void
    {
        $this->createTrap('current_setting(text)', returns: 'text');
        $role = TestEnvironment::perThread('ppa_test_foreign_operators');
        $this->connection->beginTransaction();

        try {
            $this->connection->exec("CREATE ROLE \"{$role}\"; SET LOCAL password_encryption = 'scram-sha-256'");
            $this->search(self::quotedSchema() . ", {$searchPath}");

            $this->connection->changePassword($role, 'secret');

            $statement = $this->connection->query(
                "SELECT rolpassword FROM pg_catalog.pg_authid WHERE rolname OPERATOR(pg_catalog.=) '{$role}'",
            );
            self::assertNotFalse($statement);
            $secret = $statement->fetchColumn();
            self::assertIsString($secret);
            self::assertStringStartsWith('SCRAM-SHA-256$', $secret);
        } finally {
            // Removes the role as well.
            $this->connection->rollBack();
        }
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetAvailableCollationsCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        $collations = $this->connection->getAvailableCollations();
        // Like the operators, it comes before the one of PostgreSQL when pg_catalog is behind it in the search path.
        $this->connection->exec(
            'CREATE VIEW ' . self::quotedSchema() . ".pg_collation AS SELECT 'other.collation'::name AS collname",
        );
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertNotSame([], $collations);
        self::assertSame($collations, $this->connection->getAvailableCollations());
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetDatabaseCommentCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        $this->createNamesakes();
        $this->connection->beginTransaction();

        try {
            $this->connection->exec('COMMENT ON DATABASE ' . self::DATABASE . " IS 'Maintenance'");
            $this->search(self::quotedSchema() . ", {$searchPath}");

            self::assertSame('Maintenance', $this->connection->getDatabaseComment(self::DATABASE));
        } finally {
            // Brings back the comment of the server.
            $this->connection->rollBack();
        }
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetDatabaseOwnerCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        $owner = $this->connection->getDatabaseOwner(self::DATABASE);
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertNotNull($owner);
        self::assertSame($owner, $this->connection->getDatabaseOwner(self::DATABASE));
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetDatabasesCallsNoOperatorOrFunctionOfAnotherSchema(string $searchPath): void
    {
        $this->createTrap('pg_encoding_to_char(integer)', returns: 'name');
        $this->createNamesakes();
        $this->connection->beginTransaction();

        try {
            // The query compares the catalog of a comment only when the database has one.
            $this->connection->exec('COMMENT ON DATABASE ' . self::DATABASE . " IS 'Maintenance'");
            $this->search(self::quotedSchema() . ", {$searchPath}");

            self::assertSame('Maintenance', $this->database()['datcomment']);
        } finally {
            // Brings back the comment of the server.
            $this->connection->rollBack();
        }
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetDatabasesCallsNoFunctionOfAnotherSchemaToFindThoseOfTheUser(string $searchPath): void
    {
        $this->createTrap('pg_has_role(name, text)', returns: 'boolean');
        $this->configure('owned_only', true);
        $owner = $this->database()['datowner'];
        $role = '"' . TestEnvironment::perThread('ppa_test_foreign_operators') . '"';
        $this->connection->beginTransaction();

        try {
            // A superuser sees all databases. A member of the role that owns a database sees it as well, and may use
            // the schema with the function.
            $this->connection->exec("CREATE ROLE {$role}; GRANT \"{$owner}\" TO {$role}; SET LOCAL ROLE {$role}");
            $this->search(self::quotedSchema() . ", {$searchPath}");

            self::assertFalse($this->connection->isSuperUser());
            self::assertSame($owner, $this->database()['datowner']);
        } finally {
            // Removes the role as well.
            $this->connection->rollBack();
        }
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetMemberOfCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        $this->createNamesakes();
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertContains(self::ROLE_WITH_MEMBERS, $this->connection->getMemberOf(self::ROLE));
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetMembersCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        $this->createNamesakes();
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertContains(self::ROLE, $this->connection->getMembers(self::ROLE_WITH_MEMBERS));
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetRoleCallsNoOperatorOrFunctionOfAnotherSchema(string $searchPath): void
    {
        $this->createTrapsForTheExpiry();
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertSame(self::ROLE, $this->connection->getRole(self::ROLE)?->Name);
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetRolesCallsNoOperatorOrFunctionOfAnotherSchema(string $searchPath): void
    {
        $this->createTrapsForTheExpiry();
        $this->search(self::quotedSchema() . ", {$searchPath}");

        $names = array_map(
            static fn (Role $role): string => $role->Name,
            $this->connection->getRoles(excludeRolename: self::ROLE),
        );

        self::assertContains(self::ROLE_WITH_MEMBERS, $names);
        self::assertNotContains(self::ROLE, $names);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testGetSchemaNamesCallsNoOperatorOfAnotherSchema(bool $showSystem): void
    {
        $this->configure('show_system', $showSystem);
        $this->search(self::quotedSchema());

        self::assertContains(self::schema(), $this->connection->getSchemaNames());
    }

    /**
     * @param list<string> $schemas
     */
    #[TestWith([self::DEFAULT_SEARCH_PATH, ['public']])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG, ['pg_catalog', 'public']])]
    public function testGetSearchPathCallsNoFunctionOfAnotherSchema(string $searchPath, array $schemas): void
    {
        // PostgreSQL has one for an array of any type, so it prefers one for exactly the type of the names.
        $this->createTrap('unnest(name[])', returns: 'SETOF name');
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertSame([self::schema(), ...$schemas], $this->connection->getSearchPath());
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetTablespaceCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        $this->createNamesakes();
        $this->connection->beginTransaction();

        try {
            // The query compares the catalog of a comment only when the tablespace has one.
            $this->connection->exec('COMMENT ON TABLESPACE ' . self::TABLESPACE . " IS 'Fast disks'");
            $this->search(self::quotedSchema() . ", {$searchPath}");

            self::assertSame('Fast disks', (string)$this->connection->getTablespace(self::TABLESPACE)?->Comment);
        } finally {
            // Brings back the comment of the server.
            $this->connection->rollBack();
        }
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetTablespacesCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        $this->createNamesakes();
        $this->connection->beginTransaction();

        try {
            $this->connection->exec('COMMENT ON TABLESPACE ' . self::TABLESPACE . " IS 'Fast disks'");
            $this->search(self::quotedSchema() . ", {$searchPath}");

            self::assertSame('Fast disks', $this->tablespaceComments(all: true)[self::TABLESPACE] ?? null);
        } finally {
            // Brings back the comment of the server.
            $this->connection->rollBack();
        }
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetTablespacesCallsNoOperatorOfAnotherSchemaToLeaveOutThoseOfTheSystem(
        string $searchPath,
    ): void {
        $this->configure('show_system', false);
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertArrayNotHasKey(self::TABLESPACE, $this->tablespaceComments(all: false));
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetTypeNamesCallsNoOperatorOfTheSchema(string $searchPath): void
    {
        $this->search($searchPath);

        self::assertContains('integer', $this->connection->getTypeNames(self::schema()));
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testIsSuperUserCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        // The tests connect as a superuser, as they create roles and databases.
        $statement = $this->connection->query('SELECT current_user');
        self::assertNotFalse($statement);
        $username = $statement->fetchColumn();
        self::assertIsString($username);
        $this->createNamesakes();
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertTrue($this->connection->isSuperUser($username));
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testGetRoutinesCallsNoFunctionOfAnotherSchemaForTheArguments(string $searchPath): void
    {
        // PostgreSQL has the first two for any types, so it prefers those for exactly the types of the arguments.
        $this->createTrap('unnest(oidvector)', returns: 'SETOF oid');
        $this->createTrap('concat(text, text)', returns: 'text');
        $this->createTrap('format_type(oid, integer)', returns: 'text');
        $this->connection->exec(
            'CREATE FUNCTION ' . self::quotedSchema() . ".total(a integer, b text) RETURNS integer LANGUAGE sql
                AS 'SELECT a'",
        );
        $this->search(self::quotedSchema() . ", {$searchPath}");

        self::assertSame('IN integer, IN text', $this->total()->Signature->IdentityArguments);
    }

    public function testGetRoutinesCallsNoOperatorOfAnotherSchemaForTheCommentBeforePostgreSql14(): void
    {
        $this->connection->exec(
            'CREATE FUNCTION ' . self::quotedSchema() . ".total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a';
            COMMENT ON FUNCTION " . self::quotedSchema() . ".total IS 'Totals'",
        );
        $this->search(self::quotedSchema());
        $this->connection->beginTransaction();

        try {
            // There, the code of this function is text, so its operators depend on the search path. The rollback brings
            // back the code of the server.
            $this->connection->exec(
                "CREATE OR REPLACE FUNCTION pg_catalog.obj_description(oid, name) RETURNS text LANGUAGE sql STABLE
                    AS 'SELECT description FROM pg_catalog.pg_description WHERE objoid = \$1 AND classoid = (
                        SELECT oid FROM pg_catalog.pg_class WHERE relname = \$2 AND relnamespace = 11
                    ) AND objsubid = 0'",
            );

            self::assertSame('Totals', $this->total()->Comment);
        } finally {
            $this->connection->rollBack();
        }
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testCreateFunctionCallsNoOperatorOfTheSchema(string $searchPath): void
    {
        $this->search($searchPath);

        // The comment makes it look for the new function.
        $this->connection->createFunction(
            signature: new Signature(self::schema(), 'total', arguments: 'a integer'),
            returns: 'integer',
            implementation: new Implementation('sql', 'SELECT a'),
            options: new Options(),
            comment: 'Totals',
        );

        self::assertSame('Totals', $this->total()->Comment);
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testAlterRoutineCallsNoOperatorOfAnotherSchema(string $searchPath): void
    {
        // Rows make it read all the estimates.
        $this->connection->exec(
            'CREATE FUNCTION ' . self::quotedSchema() . ".total(a integer) RETURNS SETOF integer LANGUAGE sql ROWS 5
                AS 'SELECT a'",
        );
        $this->search(self::quotedSchema() . ", {$searchPath}");
        $routine = $this->total();

        $this->connection->alterRoutine(
            routine: $routine,
            signature: $routine->Signature,
            owner: $routine->Owner,
            implementation: new Implementation('sql', 'SELECT a + 1'),
            attributes: $routine->Attributes,
            comment: $routine->Comment,
        );

        $altered = $this->total();

        self::assertSame('SELECT a + 1', $altered->Implementation->Source);
        self::assertSame(5.0, $altered->Attributes->ResultRows);
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testAlterRoutineCallsNoOperatorOfAnotherSchemaToRenameAndMoveTheRoutine(string $searchPath): void
    {
        $this->connection->exec(
            'CREATE FUNCTION ' . self::quotedSchema() . ".total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'",
        );
        $this->search(self::quotedSchema() . ", {$searchPath}");
        $routine = $this->total();

        $this->connection->alterRoutine(
            routine: $routine,
            signature: new Signature(self::otherSchema(), 'sum'),
            owner: $routine->Owner,
            implementation: $routine->Implementation,
            attributes: $routine->Attributes,
            comment: $routine->Comment,
        );

        $altered = $this->connection->getRoutine($routine->Oid);

        self::assertNotNull($altered);
        self::assertSame(self::otherSchema(), $altered->Signature->Schema);
        self::assertSame('sum', $altered->Signature->Name);
    }

    #[TestWith([self::DEFAULT_SEARCH_PATH])]
    #[TestWith([self::SEARCH_PATH_WITH_PG_CATALOG])]
    public function testUpdateRoleCallsNoOperatorOrFunctionOfAnotherSchemaToRevokeAMembership(string $searchPath): void
    {
        $this->createTrap('current_setting(text)', returns: 'text');
        $this->createNamesakes();
        $role = TestEnvironment::perThread('ppa_test_foreign_operators');
        // updateRole() has a transaction of its own, so an aborted run of this thread can have left the role behind.
        $this->connection->exec("DROP ROLE IF EXISTS \"{$role}\"");
        $this->connection->exec("CREATE ROLE \"{$role}\" IN ROLE " . self::ROLE);

        try {
            $this->search(self::quotedSchema() . ", {$searchPath}");

            $this->connection->updateRole(new Role($role));

            self::assertSame([], $this->connection->getMemberOf($role));
        } finally {
            $this->connection->exec("DROP ROLE \"{$role}\"");
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        RunningServer::logIn();
        $this->connection = RunningServer::connection();
        $this->connection->exec('CREATE SCHEMA ' . self::quotedSchema());
        $this->connection->exec('CREATE SCHEMA "' . self::otherSchema() . '"');
        $schema = $this->connection->quote(self::schema());
        $this->connection->exec(
            "DO \$do\$
            DECLARE
                types CONSTANT text[] := ARRAY[
                    'name', 'text', 'oid', 'oidvector', 'integer', 'real', 'double precision', '\"char\"'
                ];
                left_type text;
                right_type text;
                operator text;
            BEGIN
                FOREACH left_type IN ARRAY types LOOP
                    FOREACH right_type IN ARRAY types LOOP
                        EXECUTE pg_catalog.format(
                            'CREATE FUNCTION %I.trap(%s, %s) RETURNS boolean LANGUAGE plpgsql
                                AS \$\$BEGIN RAISE EXCEPTION ''A query called an operator of the schema.''; END\$\$',
                            {$schema}, left_type, right_type
                        );

                        FOREACH operator IN ARRAY ARRAY['=', '<>', '>', '>=', '!~', '||'] LOOP
                            EXECUTE pg_catalog.format(
                                'CREATE OPERATOR %I.%s (FUNCTION = %1\$I.trap, LEFTARG = %3\$s, RIGHTARG = %4\$s)',
                                {$schema}, operator, left_type, right_type
                            );
                        END LOOP;
                    END LOOP;
                END LOOP;
            END
            \$do\$",
        );
        $this->createTrap('trap(oid, regclass)', returns: 'boolean');
        $this->createTrap('trap(boolean, boolean)', returns: 'boolean');
        // LIKE calls the first one, NOT LIKE the second one.
        $this->connection->exec(
            'CREATE OPERATOR ' . self::quotedSchema() . '.~~ (
                FUNCTION = ' . self::quotedSchema() . '.trap, LEFTARG = name, RIGHTARG = name
            );
            CREATE OPERATOR ' . self::quotedSchema() . '.!~~ (
                FUNCTION = ' . self::quotedSchema() . '.trap, LEFTARG = name, RIGHTARG = name
            );
            CREATE OPERATOR ' . self::quotedSchema() . '.= (
                FUNCTION = ' . self::quotedSchema() . '.trap, LEFTARG = oid, RIGHTARG = regclass
            );
            CREATE OPERATOR ' . self::quotedSchema() . '.= (
                FUNCTION = ' . self::quotedSchema() . '.trap, LEFTARG = boolean, RIGHTARG = boolean
            )',
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->exec('DROP SCHEMA ' . self::quotedSchema() . ', "' . self::otherSchema() . '" CASCADE');
        // Config reads the configuration file again.
        (new \ReflectionProperty(Config::class, 'conf'))->setValue(null, null);
        $_SESSION = [];
    }

    private function configure(string $setting, bool $value): void
    {
        $conf = new \ReflectionProperty(Config::class, 'conf');
        // Reads the configuration file.
        Config::showSystem();
        $configuration = $conf->getValue();
        self::assertIsArray($configuration);
        $conf->setValue(null, [$setting => $value] + $configuration);
    }

    /**
     * Creates a function in the schema that fails when a query calls it.
     */
    private function createTrap(string $signature, string $returns): void
    {
        $this->connection->exec(
            'CREATE FUNCTION ' . self::quotedSchema() . ".{$signature} RETURNS {$returns} LANGUAGE plpgsql
                AS \$\$BEGIN RAISE EXCEPTION 'A query called a function of the schema.'; END\$\$",
        );
    }

    /**
     * The function and the operator that give the expiry date of a role as text.
     */
    private function createTrapsForTheExpiry(): void
    {
        $this->createTrap('to_json(timestamptz)', returns: 'json');
        $this->createTrap('trap(json, text[])', returns: 'text');
        $this->connection->exec(
            'CREATE OPERATOR ' . self::quotedSchema() . '.#>> (
                FUNCTION = ' . self::quotedSchema() . '.trap, LEFTARG = json, RIGHTARG = text[]
            )',
        );
    }

    /**
     * Creates views and a type that come before those of PostgreSQL when pg_catalog is behind the schema in the search
     * path.
     */
    private function createNamesakes(): void
    {
        $this->connection->exec(
            'CREATE VIEW ' . self::quotedSchema() . '.pg_auth_members AS SELECT 1;
            CREATE VIEW ' . self::quotedSchema() . '.pg_database AS SELECT 1;
            CREATE VIEW ' . self::quotedSchema() . '.pg_roles AS SELECT 1;
            CREATE VIEW ' . self::quotedSchema() . '.pg_tablespace AS SELECT 1;
            CREATE VIEW ' . self::quotedSchema() . '.pg_user AS SELECT 1;
            CREATE DOMAIN ' . self::quotedSchema() . '.regclass AS integer',
        );
    }

    /**
     * @return array{datcomment: string, datowner: string}
     */
    private function database(): array
    {
        foreach ($this->connection->getDatabases() as $database) {
            if ($database['datname'] === self::DATABASE) {
                return $database;
            }
        }

        self::fail('The server has no database "' . self::DATABASE . '".');
    }

    private function search(string $searchPath): void
    {
        $this->connection->exec("SET search_path = {$searchPath}");
    }

    /**
     * @return array<string, string> The comments by the names of the tablespaces.
     */
    private function tablespaceComments(bool $all): array
    {
        $comments = [];

        foreach ($this->connection->getTablespaces($all) as $tablespace) {
            $comments[(string)$tablespace->Name] = (string)$tablespace->Comment;
        }

        return $comments;
    }

    private function total(): Routine
    {
        foreach ($this->connection->getRoutines(self::schema()) as $routine) {
            if ($routine->Signature->Name === 'total') {
                return $routine;
            }
        }

        self::fail('The schema has no function "total".');
    }

    private static function otherSchema(): string
    {
        return TestEnvironment::perThread('ppa_test_foreign_operators_moved');
    }

    private static function quotedSchema(): string
    {
        return '"' . self::schema() . '"';
    }

    private static function schema(): string
    {
        return TestEnvironment::perThread('ppa_test_foreign_operators');
    }
}
