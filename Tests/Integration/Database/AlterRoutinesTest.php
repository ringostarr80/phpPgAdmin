<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use PhpPgAdmin\Application\Exceptions\SuperuserRequiredException;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature, Volatility};
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{RunningServer, TestEnvironment};

/**
 * Unlike RoutinesTest, without a transaction around each test, as altering a routine opens one itself.
 */
#[CoversClass(PhpPgAdminConnection::class)]
final class AlterRoutinesTest extends TestCase
{
    /**
     * The SQLSTATE of a routine with the name and the arguments of another one (duplicate_function).
     */
    private const SQLSTATE_DUPLICATE_FUNCTION = '42723';

    /**
     * The SQLSTATE of a statement that the user may not run (insufficient_privilege).
     */
    private const SQLSTATE_INSUFFICIENT_PRIVILEGE = '42501';

    /**
     * The SQLSTATE of several commands in a statement that takes only one (syntax_error).
     */
    private const SQLSTATE_SYNTAX_ERROR = '42601';

    private PhpPgAdminConnection $connection;

    public function testAlterRoutineRenamesAndMovesTheRoutineAndGivesItAnotherOwnerAndComment(): void
    {
        // The old schema has another function with the old name, and the new schema one with the new name, so the
        // statements must name the arguments.
        $otherSchema = self::quote(self::otherSchema());
        $routine = $this->create(
            "CREATE FUNCTION {$otherSchema}.\"My \"\"total\"\"\"(a text) RETURNS text LANGUAGE sql AS 'SELECT a';
            CREATE FUNCTION %s.total(a text) RETURNS text LANGUAGE sql AS 'SELECT a';
            CREATE FUNCTION %1\$s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'",
        );

        $this->alter(
            $routine,
            signature: new Signature(self::otherSchema(), 'My "total"'),
            owner: self::owner(),
            comment: 'Totals <all>',
        );

        $altered = $this->reread($routine);

        self::assertSame(self::otherSchema(), $altered->Signature->Schema);
        self::assertSame('My "total"', $altered->Signature->Name);
        self::assertSame(self::owner(), $altered->Owner);
        self::assertSame('Totals <all>', $altered->Comment);
    }

    public function testAlterRoutineRenamesTheRoutineInItsSchema(): void
    {
        $routine = $this->create("CREATE FUNCTION %s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'");

        $this->alter($routine, signature: new Signature(self::schema(), 'sum'));

        $altered = $this->reread($routine);

        self::assertSame(self::schema(), $altered->Signature->Schema);
        self::assertSame('sum', $altered->Signature->Name);
    }

    public function testAlterRoutineMovesTheRoutineWithItsName(): void
    {
        $routine = $this->create("CREATE FUNCTION %s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'");

        $this->alter($routine, signature: new Signature(self::otherSchema(), 'total'));

        $altered = $this->reread($routine);

        self::assertSame(self::otherSchema(), $altered->Signature->Schema);
        self::assertSame('total', $altered->Signature->Name);
    }

    public function testAlterRoutineMovesARoutineWhoseOwnerMayCreateNothingInTheOldSchema(): void
    {
        // PostgreSQL asks for the privilege to create in the schema to rename a routine there, but not to move it away.
        $member = self::quote(self::member());
        $otherSchema = self::quote(self::otherSchema());
        $routine = $this->create(
            "CREATE FUNCTION %s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a';
            ALTER FUNCTION %1\$s.total(integer) OWNER TO {$member};
            GRANT USAGE ON SCHEMA %1\$s TO {$member};
            GRANT USAGE, CREATE ON SCHEMA {$otherSchema} TO {$member};
            SET ROLE {$member}",
        );

        $this->alter($routine, signature: new Signature(self::otherSchema(), 'total'));

        self::assertSame(self::otherSchema(), $this->reread($routine)->Signature->Schema);
    }

    public function testAlterRoutineRenamesAndMovesARoutineWhoseOwnerMayCreateNothingInTheOldSchema(): void
    {
        // The function with other arguments does not take the old name in the new schema.
        $member = self::quote(self::member());
        $otherSchema = self::quote(self::otherSchema());
        $routine = $this->create(
            "CREATE FUNCTION {$otherSchema}.total(a text) RETURNS text LANGUAGE sql AS 'SELECT a';
            CREATE FUNCTION %s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a';
            ALTER FUNCTION %1\$s.total(integer) OWNER TO {$member};
            GRANT USAGE ON SCHEMA %1\$s TO {$member};
            GRANT USAGE, CREATE ON SCHEMA {$otherSchema} TO {$member};
            SET ROLE {$member}",
        );

        $this->alter($routine, signature: new Signature(self::otherSchema(), 'sum'));

        $altered = $this->reread($routine);

        self::assertSame(self::otherSchema(), $altered->Signature->Schema);
        self::assertSame('sum', $altered->Signature->Name);
    }

    #[TestWith(['CREATE FUNCTION %s.sum(a integer) RETURNS integer LANGUAGE sql AS \'SELECT 1\''])]
    #[TestWith(['CREATE FUNCTION %2$s.total(a integer) RETURNS integer LANGUAGE sql AS \'SELECT 1\''])]
    #[TestWith(['CREATE AGGREGATE %2$s.total(integer) (SFUNC = int4pl, STYPE = integer)'])]
    #[TestWith([
        'CREATE FUNCTION %s.sum(a integer) RETURNS integer LANGUAGE sql AS \'SELECT 1\';
        CREATE FUNCTION %2$s.total(a integer) RETURNS integer LANGUAGE sql AS \'SELECT 1\'',
    ])]
    public function testAlterRoutineRenamesAndMovesTheRoutinePastTheNamesThatAreTakenOnTheWay(string $namesake): void
    {
        $this->connection->exec(sprintf($namesake, self::quotedSchema(), self::quote(self::otherSchema())));
        $routine = $this->create("CREATE FUNCTION %s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'");

        $this->alter($routine, signature: new Signature(self::otherSchema(), 'sum'));

        $altered = $this->reread($routine);

        self::assertSame(self::otherSchema(), $altered->Signature->Schema);
        self::assertSame('sum', $altered->Signature->Name);
    }

    public function testAlterRoutineRefusesTheNameOfAnotherRoutineInTheNewSchema(): void
    {
        $otherSchema = self::quote(self::otherSchema());
        $routine = $this->create(
            "CREATE FUNCTION {$otherSchema}.sum(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a';
            CREATE FUNCTION %s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'",
        );

        try {
            $this->alter($routine, signature: new Signature(self::otherSchema(), 'sum'));
            self::fail('Expected PostgreSQL to refuse the name of the other function.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_DUPLICATE_FUNCTION, $e->getCode());
            // The name that was entered, not the one that the function has on the way.
            self::assertStringContainsString('sum(integer)', $e->getMessage());
        }

        $unaltered = $this->reread($routine);

        self::assertSame(self::schema(), $unaltered->Signature->Schema);
        self::assertSame('total', $unaltered->Signature->Name);
    }

    public function testAlterRoutineGivesTheRoutineAnotherOwnerAfterTheChangesThatOnlyItsOwnerMayMake(): void
    {
        $member = self::quote(self::member());
        $owner = self::quote(self::owner());
        $schema = self::quotedSchema();
        $otherSchema = self::quote(self::otherSchema());

        // The member may give the routine to the other role, but does not have the privileges of that role itself.
        $this->connection->exec(
            "GRANT {$owner} TO {$member};
            GRANT USAGE, CREATE ON SCHEMA {$schema}, {$otherSchema} TO {$member};
            GRANT USAGE, CREATE ON SCHEMA {$otherSchema} TO {$owner};
            SET ROLE {$member}",
        );
        $routine = $this->create("CREATE FUNCTION %s.total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'");
        self::assertSame(self::member(), $routine->Owner);

        $this->alter(
            $routine,
            signature: new Signature(self::otherSchema(), 'sum'),
            owner: self::owner(),
            implementation: new Implementation('sql', 'SELECT a + 1'),
            comment: 'Totals',
        );

        $altered = $this->reread($routine);

        self::assertSame(self::owner(), $altered->Owner);
        self::assertSame(self::otherSchema(), $altered->Signature->Schema);
        self::assertSame('sum', $altered->Signature->Name);
        self::assertSame('SELECT a + 1', $altered->Implementation->Source);
        self::assertSame('Totals', $altered->Comment);
    }

    #[TestWith([
        "CREATE PROCEDURE %s.total(a integer, OUT b integer) LANGUAGE sql AS 'SELECT 1'",
        "CREATE FUNCTION %s.total(a integer, b integer) RETURNS SETOF integer LANGUAGE sql COST 1e39 AS 'SELECT 1'",
        new Attributes(Volatility::Stable, false, true, 5.0, 20.0),
    ])]
    #[TestWith([
        "CREATE FUNCTION %s.total(a integer, b integer) RETURNS integer LANGUAGE sql AS 'SELECT 1'",
        "CREATE PROCEDURE %s.total(a integer, OUT b integer) LANGUAGE sql AS 'SELECT 1'",
        new Attributes(Volatility::Volatile, false, true, 100.0, 0.0),
    ])]
    public function testAlterRoutineAltersTheRoutineThatHasANamesakeOfTheOtherKind(
        string $namesake,
        string $statement,
        Attributes $attributes,
    ): void {
        // The OUT argument of the procedure counts only when PostgreSQL looks for a procedure or for any routine.
        $otherRoutine = $this->create($namesake);
        $routine = $this->create($statement);

        $this->alter(
            $routine,
            owner: self::owner(),
            implementation: new Implementation('sql', 'SELECT 2'),
            attributes: $attributes,
            comment: 'Totals',
        );

        $altered = $this->reread($routine);

        self::assertSame(self::owner(), $altered->Owner);
        self::assertSame('SELECT 2', $altered->Implementation->Source);
        self::assertEquals($attributes, $altered->Attributes);
        self::assertSame('Totals', $altered->Comment);
        self::assertEquals($otherRoutine, $this->reread($otherRoutine));
    }

    #[TestWith([false, 'sum'])]
    #[TestWith([true, 'total'])]
    public function testAlterRoutineRenamesOrMovesTheFunctionThatHasAProcedureAsItsNamesake(
        bool $isMoved,
        string $name,
    ): void {
        $procedure = $this->create("CREATE PROCEDURE %s.total(a integer, OUT b integer) LANGUAGE sql AS 'SELECT 1'");
        $function = $this->create(
            "CREATE FUNCTION %s.total(a integer, b integer) RETURNS integer LANGUAGE sql AS 'SELECT 1'",
        );
        $schema = $isMoved
            ? self::otherSchema()
            : self::schema();

        $this->alter($function, signature: new Signature($schema, $name));

        $altered = $this->reread($function);

        self::assertSame($schema, $altered->Signature->Schema);
        self::assertSame($name, $altered->Signature->Name);
        self::assertEquals($procedure, $this->reread($procedure));
    }

    public function testAlterRoutineRemovesTheComment(): void
    {
        $routine = $this->create(
            "CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql AS 'SELECT 1';
            COMMENT ON FUNCTION %1\$s.one() IS 'One'",
        );

        $this->alter($routine, comment: '');

        self::assertSame('', $this->reread($routine)->Comment);
    }

    public function testAlterRoutineSetsTheAttributesOfAFunction(): void
    {
        $routine = $this->create("CREATE FUNCTION %s.numbers() RETURNS SETOF integer LANGUAGE sql AS 'SELECT 1'");

        $this->alter($routine, attributes: new Attributes(Volatility::Immutable, true, true, 0.5, 20.0));

        $attributes = $this->reread($routine)->Attributes;

        self::assertSame(Volatility::Immutable, $attributes->Volatility);
        self::assertTrue($attributes->IsStrict);
        self::assertTrue($attributes->IsSecurityDefiner);
        self::assertSame(0.5, $attributes->ExecutionCost);
        self::assertSame(20.0, $attributes->ResultRows);
    }

    public function testAlterRoutineSetsTheAttributesOfAFunctionBackToTheDefaults(): void
    {
        $routine = $this->create(
            "CREATE FUNCTION %s.numbers() RETURNS SETOF integer LANGUAGE sql
                STABLE STRICT SECURITY DEFINER COST 3 ROWS 5 AS 'SELECT 1'",
        );

        $this->alter($routine, attributes: new Attributes(Volatility::Volatile, false, false, 100.0, 1_000.0));

        $attributes = $this->reread($routine)->Attributes;

        self::assertSame(Volatility::Volatile, $attributes->Volatility);
        self::assertFalse($attributes->IsStrict);
        self::assertFalse($attributes->IsSecurityDefiner);
        self::assertSame(100.0, $attributes->ExecutionCost);
        self::assertSame(1_000.0, $attributes->ResultRows);
    }

    public function testAlterRoutineSetsTheSecurityOfAProcedure(): void
    {
        $routine = $this->create("CREATE PROCEDURE %s.refresh() LANGUAGE sql AS 'SELECT 1'");
        $attributes = $routine->Attributes;

        $this->alter(
            $routine,
            attributes: new Attributes(
                $attributes->Volatility,
                $attributes->IsStrict,
                true,
                $attributes->ExecutionCost,
                $attributes->ResultRows,
            ),
        );

        self::assertTrue($this->reread($routine)->Attributes->IsSecurityDefiner);
    }

    public function testAlterRoutineReplacesTheCodeAndKeepsTheAttributesThatTheFormDoesNotShow(): void
    {
        // The default value has a line break and the keyword AS, which the definition that PostgreSQL writes has too.
        $routine = $this->create(
            "CREATE FUNCTION %s.numbers(a integer, b text DEFAULT 'x
                AS y') RETURNS SETOF integer LANGUAGE plpgsql STABLE STRICT PARALLEL SAFE LEAKPROOF COST 5 ROWS 7
                SET search_path = public, pg_temp SET work_mem = '64MB'
                AS 'BEGIN RETURN NEXT a; END'",
        );
        $catalogRow = $this->catalogRow($routine);

        $this->alter($routine, implementation: new Implementation('plpgsql', 'BEGIN RETURN NEXT a + 1; END'));

        self::assertSame('BEGIN RETURN NEXT a + 1; END', $this->reread($routine)->Implementation->Source);
        self::assertSame($catalogRow, $this->catalogRow($routine));
    }

    /**
     * DROP EXTENSION drops the routines that depend on the extension. In a database of its own, as the tests of the
     * other threads would find the extension in the one that all of them use.
     *
     * @param 'FUNCTION'|'PROCEDURE' $kind
     */
    #[TestWith(['FUNCTION', 'RETURNS integer'])]
    #[TestWith(['PROCEDURE', ''])]
    public function testAlterRoutineReplacesTheCodeAndKeepsTheExtensionsThatTheRoutineDependsOn(
        string $kind,
        string $returns,
    ): void {
        $databaseName = TestEnvironment::perThread('ppa_test_alter_routines_extensions');
        $database = self::quote($databaseName);
        $administrator = $this->connection;
        // Removes what an aborted run left behind.
        $administrator->exec("DROP DATABASE IF EXISTS {$database}");
        $administrator->exec("CREATE DATABASE {$database} TEMPLATE template0");

        try {
            $this->connection = RunningServer::connection($databaseName);
            $schema = self::quotedSchema();
            $this->connection->exec("CREATE SCHEMA {$schema}; CREATE EXTENSION \"uuid-ossp\" SCHEMA public");
            $routine = $this->create(
                "CREATE {$kind} %s.one(a integer) {$returns} LANGUAGE sql AS 'SELECT 1';
                CREATE {$kind} %1\$s.one(a text) {$returns} LANGUAGE sql AS 'SELECT 1';
                ALTER {$kind} %1\$s.one(integer) DEPENDS ON EXTENSION plpgsql;
                ALTER {$kind} %1\$s.one(text) DEPENDS ON EXTENSION plpgsql;
                ALTER {$kind} %1\$s.one(text) DEPENDS ON EXTENSION \"uuid-ossp\"",
            );
            $extensions = $this->extensionsOfRoutines();
            self::assertCount(3, $extensions);

            $this->alter($routine, implementation: new Implementation('sql', 'SELECT 2'));

            self::assertSame('SELECT 2', $this->reread($routine)->Implementation->Source);
            self::assertSame($extensions, $this->extensionsOfRoutines());
        } finally {
            // Closes the connection to the database, which PostgreSQL would refuse to drop.
            $this->connection = $administrator;
            $administrator->exec("DROP DATABASE IF EXISTS {$database}");
        }
    }

    #[TestWith(["AS 'SELECT 1'", 'SELECT 2'])]
    #[TestWith(['BEGIN ATOMIC SELECT 1; END', 'BEGIN ATOMIC SELECT 2; END'])]
    public function testAlterRoutineReplacesTheCodeAndKeepsAllDigitsOfTheCostAndTheRows(
        string $body,
        string $source,
    ): void {
        // The definition that PostgreSQL writes has only six digits of them.
        $routine = $this->create(
            "CREATE FUNCTION %s.numbers() RETURNS SETOF integer LANGUAGE sql COST 1234567 ROWS 7654321 {$body}",
        );
        $catalogRow = $this->catalogRow($routine);

        $this->alter($routine, implementation: new Implementation('sql', $source));

        self::assertStringContainsString('SELECT 2', $this->reread($routine)->Implementation->Source);
        self::assertSame($catalogRow, $this->catalogRow($routine));
    }

    public function testAlterRoutineKeepsAllDigitsOfTheCostWithAServerThatShowsOnlySix(): void
    {
        // The default before PostgreSQL 12. The routine is read with six digits too, so they are not all there.
        $this->connection->exec('SET extra_float_digits = 0');
        $routine = $this->create("CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql COST 1234567 AS 'SELECT 1'");
        self::assertSame(1_234_570.0, $routine->Attributes->ExecutionCost);

        $this->alter($routine, implementation: new Implementation('sql', 'SELECT 2'));

        $this->connection->exec('RESET extra_float_digits');
        $altered = $this->reread($routine);

        self::assertSame('SELECT 2', $altered->Implementation->Source);
        self::assertSame(1_234_567.0, $altered->Attributes->ExecutionCost);
    }

    public function testAlterRoutineReplacesTheCodeAndSetsAnotherCost(): void
    {
        $routine = $this->create(
            "CREATE FUNCTION %s.numbers() RETURNS SETOF integer LANGUAGE sql COST 1234567 ROWS 7654321 AS 'SELECT 1'",
        );
        $attributes = $routine->Attributes;

        $this->alter(
            $routine,
            implementation: new Implementation('sql', 'SELECT 2'),
            attributes: new Attributes(
                $attributes->Volatility,
                $attributes->IsStrict,
                $attributes->IsSecurityDefiner,
                2_345_678.0,
                $attributes->ResultRows,
            ),
        );

        $altered = $this->reread($routine);

        self::assertSame('SELECT 2', $altered->Implementation->Source);
        self::assertSame(2_345_678.0, $altered->Attributes->ExecutionCost);
        self::assertSame(7_654_321.0, $altered->Attributes->ResultRows);
    }

    #[TestWith(["integer LANGUAGE sql COST 1e39 AS 'SELECT 1'", 'SELECT 2'])]
    #[TestWith(["SETOF integer LANGUAGE sql COST 1e39 ROWS 20 AS 'SELECT 1'", 'SELECT 2'])]
    #[TestWith(["SETOF integer LANGUAGE sql COST 5 ROWS 1e39 AS 'SELECT 1'", 'SELECT 2'])]
    #[TestWith([
        'SETOF integer LANGUAGE sql COST 1e39 ROWS 1e39 BEGIN ATOMIC SELECT 1; END',
        'BEGIN ATOMIC SELECT 2; END',
    ])]
    public function testAlterRoutineReplacesTheCodeOfAFunctionWithAnInfiniteCostOrInfiniteRows(
        string $definition,
        string $source,
    ): void {
        // PostgreSQL stores 1e39 as Infinity, but does not take the COST Infinity of its own definition.
        $routine = $this->create("CREATE FUNCTION %s.numbers() RETURNS {$definition}");
        $catalogRow = $this->catalogRow($routine);
        self::assertContains(INF, [$routine->Attributes->ExecutionCost, $routine->Attributes->ResultRows]);

        $this->alter($routine, implementation: new Implementation('sql', $source));

        self::assertStringContainsString('SELECT 2', $this->reread($routine)->Implementation->Source);
        self::assertSame($catalogRow, $this->catalogRow($routine));
    }

    #[TestWith([1e39, 20.0, 'COST must be at most 3.4028235E+38.'])]
    #[TestWith([5.0, 1e39, 'ROWS must be at most 3.4028235E+38.'])]
    public function testAlterRoutineRejectsACostOrRowsThatPostgreSqlWouldStoreAsInfinity(
        float $cost,
        float $rows,
        string $expectedMessage,
    ): void {
        $routine = $this->create(
            "CREATE FUNCTION %s.numbers() RETURNS SETOF integer LANGUAGE sql COST 5 ROWS 20 AS 'SELECT 1'",
        );
        $attributes = $routine->Attributes;
        $message = '';

        try {
            $this->alter(
                $routine,
                implementation: new Implementation('sql', 'SELECT 2'),
                attributes: new Attributes(
                    $attributes->Volatility,
                    $attributes->IsStrict,
                    $attributes->IsSecurityDefiner,
                    $cost,
                    $rows,
                ),
            );
        } catch (\UnexpectedValueException $e) {
            $message = $e->getMessage();
        }

        self::assertSame($expectedMessage, $message);
        self::assertFalse($this->connection->inTransaction());
        self::assertEquals($routine, $this->reread($routine));
    }

    #[TestWith([
        "CREATE FUNCTION %s.tagged() RETURNS text LANGUAGE sql AS \$q\$SELECT '\$function' || '\$functionx'\$q\$",
    ])]
    #[TestWith(["CREATE PROCEDURE %s.tagged() LANGUAGE sql AS \$q\$SELECT '\$procedure'\$q\$"])]
    public function testAlterRoutineReplacesCodeThatHasTheTagOfTheDollarQuotes(string $statement): void
    {
        // PostgreSQL quotes the code in its definition with $function$ or $procedure$, with x added until the code does
        // not contain the tag.
        $routine = $this->create($statement);

        $this->alter($routine, implementation: new Implementation('sql', "SELECT 'new'"));

        self::assertSame("SELECT 'new'", $this->reread($routine)->Implementation->Source);
    }

    #[TestWith(['RETURN a + 2', 'RETURN (a + 2)'])]
    #[TestWith(["-- The number after the next\nRETURN a + 2", 'RETURN (a + 2)'])]
    #[TestWith(['SELECT a + 2', 'SELECT a + 2'])]
    public function testAlterRoutineReplacesABodyInStandardSql(string $source, string $expected): void
    {
        $routine = $this->create('CREATE FUNCTION %s.add(a integer) RETURNS integer LANGUAGE sql RETURN a + 1');

        $this->alter($routine, implementation: new Implementation('sql', $source));

        self::assertSame($expected, $this->reread($routine)->Implementation->Source);
    }

    #[TestWith(['RETURN %1$s.zero()', 'RETURN (%1$s.zero() + 1)', 'RETURN (zero() + 1)'])]
    #[TestWith([
        'BEGIN ATOMIC SELECT count(*) FROM %1$s.accounts; END',
        'BEGIN ATOMIC SELECT count(*) + 1 FROM %1$s.accounts; END',
        "BEGIN ATOMIC\n SELECT (count(*) + 1)\n    FROM accounts;\nEND",
    ])]
    public function testAlterRoutineReplacesABodyInStandardSqlThatNamesTheSchemaOfTheRoutine(
        string $source,
        string $newSource,
        string $expected,
    ): void {
        $routine = $this->create(
            "CREATE TABLE %1\$s.accounts (id integer);
            CREATE FUNCTION %1\$s.zero() RETURNS bigint LANGUAGE sql AS 'SELECT 0::bigint';
            CREATE FUNCTION %1\$s.count_accounts() RETURNS bigint LANGUAGE sql {$source}",
        );

        $this->alter(
            $routine,
            implementation: new Implementation('sql', sprintf($newSource, self::quotedSchema())),
        );

        self::assertSame($expected, $this->reread($routine)->Implementation->Source);
    }

    public function testAlterRoutineKeepsTheTableOfABodyInStandardSqlThatHasANamesakeInTheSchemaOfTheRoutine(): void
    {
        // The search path has only the other schema, whose table the body names. Without that schema, the name would
        // mean the table in the schema of the routine.
        $otherSchema = self::quote(self::otherSchema());
        $this->connection->exec("SET search_path = {$otherSchema}");
        $routine = $this->create(
            "CREATE TABLE %1\$s.accounts (id integer);
            CREATE TABLE {$otherSchema}.accounts (id integer);
            INSERT INTO {$otherSchema}.accounts VALUES (1);
            CREATE FUNCTION %1\$s.count_accounts() RETURNS bigint LANGUAGE sql
                BEGIN ATOMIC SELECT count(*) FROM {$otherSchema}.accounts; END",
        );
        $source = str_replace('count(*)', 'count(id)', $routine->Implementation->Source);

        $this->alter($routine, implementation: new Implementation('sql', $source));

        self::assertStringContainsString('count(accounts.id)', $this->reread($routine)->Implementation->Source);
        self::assertSame(1, $this->countAccounts());
    }

    #[TestWith(['BEGIN ATOMIC SELECT count(id) FROM accounts; END'])]
    #[TestWith(['RETURN (SELECT count(id) FROM accounts)'])]
    public function testAlterRoutineTakesTheTableInTheSchemaOfTheRoutineInPlaceOfABodyInStandardSql(
        string $source,
    ): void {
        // Like for a new routine, the table in its schema comes before the one that the search path finds.
        $otherSchema = self::quote(self::otherSchema());
        $this->connection->exec("SET search_path = {$otherSchema}");
        $routine = $this->create(
            "CREATE TABLE %1\$s.accounts (id integer);
            CREATE TABLE {$otherSchema}.accounts (id integer);
            INSERT INTO %1\$s.accounts VALUES (1);
            CREATE FUNCTION %1\$s.count_accounts() RETURNS bigint LANGUAGE sql
                BEGIN ATOMIC SELECT count(*) FROM %1\$s.accounts; END",
        );

        $this->alter($routine, implementation: new Implementation('sql', $source));

        self::assertSame(1, $this->countAccounts());
    }

    #[TestWith(['BEGIN ATOMIC SELECT count(id) FROM accounts; END'])]
    #[TestWith(['SELECT count(id) FROM accounts'])]
    public function testAlterRoutineFindsATableThatOnlyTheSchemaOfTheRoutineHasInPlaceOfABodyInStandardSql(
        string $source,
    ): void {
        $routine = $this->create(
            'CREATE TABLE %1$s.accounts (id integer);
            CREATE FUNCTION %1$s.count_accounts() RETURNS bigint LANGUAGE sql RETURN 0::bigint',
        );

        // PostgreSQL looks for the table when it replaces the function.
        $this->alter($routine, implementation: new Implementation('sql', $source));

        self::assertStringContainsString('FROM accounts', $this->reread($routine)->Implementation->Source);
    }

    public function testGetRoutineReadsABodyInStandardSqlAsTheSchemaOfTheRoutineUnderstandsIt(): void
    {
        // The search path has only the other schema.
        $otherSchema = self::quote(self::otherSchema());
        $this->connection->exec("SET search_path = {$otherSchema}");
        $routine = $this->create(
            "CREATE TYPE {$otherSchema}.amount AS (total integer);
            CREATE TABLE %1\$s.accounts (id integer);
            CREATE TABLE %1\$s.orders (id integer);
            CREATE TABLE {$otherSchema}.orders (id integer);
            CREATE TABLE {$otherSchema}.payments (id integer);
            CREATE FUNCTION %1\$s.count_all(a {$otherSchema}.amount) RETURNS bigint LANGUAGE sql
                BEGIN ATOMIC
                    SELECT count(*) FROM %1\$s.accounts, {$otherSchema}.orders, {$otherSchema}.payments;
                END",
        );
        $statement = $this->connection->query('SHOW search_path');
        self::assertNotFalse($statement);

        // PostgreSQL writes the name of the other schema without quotes, as it needs none.
        self::assertSame(
            "BEGIN ATOMIC\n SELECT count(*) AS count\n    FROM accounts,\n     " . self::otherSchema()
                . ".orders,\n     payments;\nEND",
            $routine->Implementation->Source,
        );
        // The rest is as the search path of the connection has it, which stays.
        self::assertSame('IN amount', $routine->Signature->IdentityArguments);
        self::assertSame(self::otherSchema(), $statement->fetchColumn());
        self::assertFalse($this->connection->inTransaction());
    }

    public function testAlterRoutineFindsWhatTheNewCodeNamesInTheSchemaOfTheRoutine(): void
    {
        $routine = $this->create(
            "CREATE TABLE %s.accounts (id integer);
            CREATE FUNCTION %1\$s.count_accounts() RETURNS bigint LANGUAGE sql AS 'SELECT 0::bigint'",
        );

        // PostgreSQL looks for the table when it replaces the function.
        $this->alter($routine, implementation: new Implementation('sql', 'SELECT count(*) FROM accounts'));

        self::assertSame('SELECT count(*) FROM accounts', $this->reread($routine)->Implementation->Source);
    }

    public function testAlterRoutineAltersTheRoutineWhoseTypeHasANamesakeInItsSchema(): void
    {
        // The search path has only the other schema, so the arguments name the type of that schema without it.
        $otherSchema = self::quote(self::otherSchema());
        $this->connection->exec("SET search_path = {$otherSchema}");
        $namesake = $this->create(
            "CREATE TYPE %s.amount AS (total integer);
            CREATE TYPE {$otherSchema}.amount AS (total integer);
            CREATE FUNCTION %1\$s.total(a %1\$s.amount) RETURNS integer LANGUAGE sql AS 'SELECT 1'",
        );
        $routine = $this->create(
            "CREATE FUNCTION %s.total(a {$otherSchema}.amount) RETURNS integer LANGUAGE sql AS 'SELECT 2'",
        );
        self::assertSame('IN amount', $routine->Signature->IdentityArguments);

        $this->alter($routine, implementation: new Implementation('sql', 'SELECT 3'), comment: 'Totals');

        $altered = $this->reread($routine);
        $unaltered = $this->reread($namesake);

        self::assertSame(['SELECT 3', 'Totals'], [$altered->Implementation->Source, $altered->Comment]);
        self::assertSame(['SELECT 1', ''], [$unaltered->Implementation->Source, $unaltered->Comment]);
    }

    public function testAlterRoutineReplacesABodyInStandardSqlWhenTheSearchPathHasAnotherTypeOidFirst(): void
    {
        // PostgreSQL searches pg_catalog first, unless the search path has it at another place.
        $otherSchema = self::quote(self::otherSchema());
        $this->connection->exec("SET search_path = {$otherSchema}, pg_catalog");
        $routine = $this->create(
            "CREATE DOMAIN {$otherSchema}.oid AS integer;
            CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql RETURN 1",
        );
        self::assertSame('RETURN 1', $routine->Implementation->Source);

        $this->alter($routine, implementation: new Implementation('sql', 'RETURN 2'));

        self::assertSame('RETURN 2', $this->reread($routine)->Implementation->Source);
    }

    public function testGetRoutineGivesTextThatOnlyLooksLikeABodyInStandardSqlAsItIs(): void
    {
        // PostgreSQL refuses this text as code, unless it is told not to look.
        $this->connection->exec('SET check_function_bodies = off');

        $routine = $this->create("CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql AS 'RETURN 1'");

        self::assertSame('RETURN 1', $routine->Implementation->Source);
    }

    public function testAlterRoutineRunsNoOtherCommandAfterTextThatLooksLikeABodyInStandardSql(): void
    {
        // Another user could have created the function, to get the command run by whoever alters it.
        $this->connection->exec('SET check_function_bodies = off');
        $routine = $this->create(
            "CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql AS 'RETURN 1; CREATE TABLE %1\$s.trap ()'",
        );
        $source = str_replace('RETURN 1', 'RETURN 2', $routine->Implementation->Source);

        try {
            $this->alter($routine, implementation: new Implementation('sql', $source));
            self::fail('Expected PostgreSQL to refuse the second command.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_SYNTAX_ERROR, $e->getCode());
        }

        $statement = $this->connection->prepare('SELECT pg_catalog.to_regclass(:trap)');
        $statement->execute(['trap' => self::quotedSchema() . '.trap']);

        self::assertNull($statement->fetchColumn());
        self::assertFalse($this->connection->inTransaction());
        self::assertEquals($routine, $this->reread($routine));
    }

    #[TestWith(['plpgsql_call_handler', 'plpgsql'])]
    #[TestWith(['plpgsql_validator', '$libdir/plpgsql'])]
    public function testAlterRoutineReplacesTheLibraryOrTheSymbolOfACFunction(string $symbol, string $library): void
    {
        $routine = $this->create(
            "CREATE FUNCTION %s.handler() RETURNS language_handler
                LANGUAGE c AS '\$libdir/plpgsql', 'plpgsql_call_handler'",
        );

        $this->alter($routine, implementation: new Implementation('c', $symbol, $library));

        $implementation = $this->reread($routine)->Implementation;

        self::assertSame($library, $implementation->ObjectFile);
        self::assertSame($symbol, $implementation->Source);
    }

    public function testAlterRoutineWritesNothingThatDidNotChange(): void
    {
        $routine = $this->create(
            "CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql AS 'SELECT 1
                -- one';
            COMMENT ON FUNCTION %1\$s.one() IS 'The number
                one'",
        );
        $versions = $this->versions($routine);

        // Browsers post every line break of a textarea as CRLF.
        $this->alter(
            $routine,
            implementation: new Implementation('sql', str_replace("\n", "\r\n", $routine->Implementation->Source)),
            comment: str_replace("\n", "\r\n", $routine->Comment),
        );

        self::assertSame($versions, $this->versions($routine));
    }

    public function testAlterRoutineRefusesCodeInAnotherLanguage(): void
    {
        $routine = $this->create("CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql AS 'SELECT 1'");

        $this->expectException(\InvalidArgumentException::class);

        $this->alter($routine, implementation: new Implementation('plpgsql', 'BEGIN RETURN 1; END'));
    }

    public function testAlterRoutineRefusesNewCodeForARoutineWhoseCodeChangedSinceItWasRead(): void
    {
        $routine = $this->create("CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql AS 'SELECT 1'");
        $this->connection->exec(
            'CREATE OR REPLACE FUNCTION ' . self::quotedSchema() . ".one() RETURNS integer LANGUAGE sql AS 'SELECT 2'",
        );

        try {
            $this->alter($routine, implementation: new Implementation('sql', 'SELECT 3'), comment: 'Never set');
            self::fail('Expected the code that changed to be refused.');
        } catch (\UnexpectedValueException) {
            // The rollback below shows that the comment was not set either.
        }

        $altered = $this->reread($routine);

        self::assertFalse($this->connection->inTransaction());
        self::assertSame('SELECT 2', $altered->Implementation->Source);
        self::assertSame('', $altered->Comment);
    }

    /**
     * PostgreSQL does not list dynamic_library_path for other users, and knows no parameter ppa_test.level.
     *
     * @param 'FUNCTION'|'PROCEDURE' $kind
     */
    #[TestWith(['FUNCTION', 'RETURNS integer LEAKPROOF'])]
    #[TestWith(['FUNCTION', "RETURNS integer SET search_path = public SET log_min_messages = 'error'"])]
    #[TestWith(['PROCEDURE', "SET log_min_messages = 'error'"])]
    #[TestWith(['FUNCTION', "RETURNS integer SET dynamic_library_path = 'a=b'"])]
    #[TestWith(['FUNCTION', "RETURNS integer SET ppa_test.level = '1'"])]
    public function testAlterRoutineTellsThatNewCodeNeedsASuperuser(string $kind, string $clauses): void
    {
        $routine = $this->createForOwner($kind, $clauses);

        try {
            $this->alter($routine, implementation: new Implementation('sql', 'SELECT 2'), comment: 'Never set');
            self::fail('Expected PostgreSQL to refuse the code.');
        } catch (SuperuserRequiredException $e) {
            $previous = $e->getPrevious();

            self::assertInstanceOf(\PDOException::class, $previous);
            self::assertSame(self::SQLSTATE_INSUFFICIENT_PRIVILEGE, $previous->getCode());
            self::assertSame($previous->getMessage(), $e->getMessage());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertEquals($routine, $this->reread($routine));
    }

    /**
     * The owner may not create anything in the schema, which has nothing to do with the SET that every user may use.
     */
    public function testAlterRoutineTellsNothingAboutASuperuserWhenAnotherPrivilegeIsMissing(): void
    {
        $routine = $this->createForOwner('FUNCTION', "RETURNS integer SET search_path = public SET datestyle = 'ISO'");
        $this->connection->exec(
            'RESET ROLE;
            REVOKE CREATE ON SCHEMA ' . self::quotedSchema() . ' FROM ' . self::quote(self::owner()) . ';
            SET ROLE ' . self::quote(self::owner()),
        );

        try {
            $this->alter($routine, implementation: new Implementation('sql', 'SELECT 2'));
            self::fail('Expected PostgreSQL to refuse the code.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_INSUFFICIENT_PRIVILEGE, $e->getCode());
        }
    }

    public function testAlterRoutineTellsNothingAboutASuperuserWhenTheNewCodeIsWrong(): void
    {
        $routine = $this->create("CREATE FUNCTION %s.one() RETURNS integer LANGUAGE sql LEAKPROOF AS 'SELECT 1'");

        $this->expectException(\PDOException::class);

        $this->alter($routine, implementation: new Implementation('sql', 'SELECT missing_column'));
    }

    /**
     * Without new code, PostgreSQL does not check again who may set LEAKPROOF.
     */
    public function testAlterRoutineLetsTheOwnerChangeTheRestOfALeakproofFunction(): void
    {
        $routine = $this->createForOwner('FUNCTION', 'RETURNS integer LEAKPROOF');

        $this->alter($routine, signature: new Signature(self::schema(), 'uno'), comment: 'One');

        $altered = $this->reread($routine);

        self::assertSame('uno', $altered->Signature->Name);
        self::assertSame('One', $altered->Comment);
    }

    public function testAlterRoutineThatFailsLeavesTheConnectionOutOfTheTransactionAndTheRoutineAsItWas(): void
    {
        $this->create("CREATE FUNCTION %s.one(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'");
        $routine = $this->create("CREATE FUNCTION %s.two(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'");

        try {
            $this->alter($routine, signature: new Signature(self::schema(), 'one'), comment: 'Never set');
            self::fail('Expected PostgreSQL to refuse the name of the other function.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_DUPLICATE_FUNCTION, $e->getCode());
        }

        $altered = $this->reread($routine);

        self::assertFalse($this->connection->inTransaction());
        self::assertSame('two', $altered->Signature->Name);
        self::assertSame('', $altered->Comment);
    }

    #[\Override]
    protected function setUp(): void
    {
        RunningServer::logIn();
        $this->connection = RunningServer::connection();
        $this->connection->exec(
            'CREATE SCHEMA ' . self::quotedSchema() . ';
            CREATE SCHEMA ' . self::quote(self::otherSchema()) . ';
            CREATE ROLE ' . self::quote(self::owner()) . ' NOLOGIN;
            CREATE ROLE ' . self::quote(self::member()) . ' NOLOGIN NOINHERIT',
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->exec(
            'RESET ROLE;
            DROP SCHEMA ' . self::quotedSchema() . ', ' . self::quote(self::otherSchema()) . ' CASCADE;
            DROP ROLE ' . self::quote(self::owner()) . ', ' . self::quote(self::member()),
        );
        $_SESSION = [];
    }

    /**
     * Alters the routine, with what the test does not give as it is.
     */
    private function alter(
        Routine $routine,
        ?Signature $signature = null,
        ?string $owner = null,
        ?Implementation $implementation = null,
        ?Attributes $attributes = null,
        ?string $comment = null,
    ): void {
        $this->connection->alterRoutine(
            routine: $routine,
            signature: $signature ?? $routine->Signature,
            owner: $owner ?? $routine->Owner,
            implementation: $implementation ?? $routine->Implementation,
            attributes: $attributes ?? $routine->Attributes,
            comment: $comment ?? $routine->Comment,
        );
    }

    /**
     * What the routine has besides its code, also what the form does not show, like PARALLEL, LEAKPROOF and SET.
     *
     * @return array<mixed>
     */
    private function catalogRow(Routine $routine): array
    {
        $statement = $this->connection->prepare(
            'SELECT pg_catalog.pg_get_function_arguments(oid) AS arguments,
                pg_catalog.pg_get_function_result(oid) AS result,
                provolatile, proisstrict, proparallel, proleakproof, procost, prorows, proconfig::text AS config
            FROM pg_catalog.pg_proc
            WHERE oid = :oid',
        );
        $statement->execute(['oid' => $routine->Oid]);
        $row = $statement->fetch();
        self::assertIsArray($row);

        return $row;
    }

    /**
     * What the function count_accounts() returns, which tells the table that it reads.
     */
    private function countAccounts(): mixed
    {
        $statement = $this->connection->query('SELECT ' . self::quotedSchema() . '.count_accounts()');
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    /**
     * Creates the routine with the statement, which has %s for the schema, and gives back the last one it creates.
     */
    private function create(string $statement): Routine
    {
        $this->connection->exec(sprintf($statement, self::quotedSchema()));

        $statement = $this->connection->query(
            'SELECT max(oid)::bigint FROM pg_catalog.pg_proc WHERE pronamespace = '
                . $this->connection->quote(self::schema()) . '::regnamespace',
        );
        self::assertNotFalse($statement);
        $oid = $statement->fetchColumn();
        self::assertIsInt($oid);

        return $this->connection->getRoutine($oid) ?? self::fail('The routine was not created.');
    }

    /**
     * Creates the routine as the superuser of the tests, gives it to the owner, who is none, and goes on as that role.
     *
     * @param 'FUNCTION'|'PROCEDURE' $kind
     * @param string $clauses What it has besides its language and its code.
     */
    private function createForOwner(string $kind, string $clauses): Routine
    {
        $owner = self::quote(self::owner());
        $schema = self::quotedSchema();
        $this->connection->exec("GRANT USAGE, CREATE ON SCHEMA {$schema} TO {$owner}");
        $routine = $this->create(
            "CREATE {$kind} %1\$s.one() {$clauses} LANGUAGE sql AS 'SELECT 1';
            ALTER {$kind} %1\$s.one() OWNER TO {$owner}",
        );
        $this->connection->exec("SET ROLE {$owner}");

        return $routine;
    }

    /**
     * The routines that depend on an extension (DEPENDS ON EXTENSION), each with the name of the extension.
     *
     * @return array<mixed>
     */
    private function extensionsOfRoutines(): array
    {
        $statement = $this->connection->query(
            "SELECT d.objid::regprocedure::text || ' ' || e.extname
            FROM pg_catalog.pg_depend d JOIN pg_catalog.pg_extension e ON e.oid = d.refobjid
            WHERE d.classid = 'pg_catalog.pg_proc'::regclass AND d.refclassid = 'pg_catalog.pg_extension'::regclass
                AND d.deptype = 'x'
            ORDER BY 1",
        );
        self::assertNotFalse($statement);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function reread(Routine $routine): Routine
    {
        return $this->connection->getRoutine($routine->Oid) ?? self::fail('The routine no longer exists.');
    }

    /**
     * The transactions that wrote the routine and its comment last, which a statement that changes nothing writes
     * too.
     *
     * @return array<mixed>
     */
    private function versions(Routine $routine): array
    {
        $statement = $this->connection->prepare(
            "SELECT p.xmin::text AS routine, d.xmin::text AS comment
            FROM pg_catalog.pg_proc p
                JOIN pg_catalog.pg_description d ON d.objoid = p.oid AND d.classoid = 'pg_catalog.pg_proc'::regclass
            WHERE p.oid = :oid",
        );
        $statement->execute(['oid' => $routine->Oid]);
        $row = $statement->fetch();
        self::assertIsArray($row);

        return $row;
    }

    private static function member(): string
    {
        return TestEnvironment::perThread('ppa_test_alter_routines_member');
    }

    private static function owner(): string
    {
        return TestEnvironment::perThread('ppa_test_alter_routines_owner');
    }

    private static function otherSchema(): string
    {
        return TestEnvironment::perThread('ppa_test_alter_routines_moved');
    }

    private static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private static function quotedSchema(): string
    {
        return self::quote(self::schema());
    }

    /**
     * The quotes show that the name of the schema is quoted in the SQL.
     */
    private static function schema(): string
    {
        return TestEnvironment::perThread('ppa_test_"alter_routines"');
    }
}
