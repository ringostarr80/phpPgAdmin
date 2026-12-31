<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\Volatility;
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{RunningServer, TestEnvironment};

#[CoversClass(PhpPgAdminConnection::class)]
final class RoutinesTest extends TestCase
{
    /**
     * The SQLSTATE of an object that others depend on (dependent_objects_still_exist).
     */
    private const SQLSTATE_DEPENDENT_OBJECTS = '2BP01';

    /**
     * Holds the open transaction of the test, so nothing of what it creates is left after it.
     */
    private PhpPgAdminConnection $connection;

    public function testGetRoutinesListsTheFunctionsAndProceduresOfTheSchemaSortedByName(): void
    {
        $this->create(
            "CREATE FUNCTION total(b integer) RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE FUNCTION total(a bigint) RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE PROCEDURE refresh() LANGUAGE sql AS 'SELECT 1';
            CREATE AGGREGATE highest(integer) (SFUNC = int4larger, STYPE = integer)",
        );

        self::assertSame(
            ['refresh ()', 'total (bigint)', 'total (integer)'],
            $this->signatures(),
            'Aggregates have a page of their own.',
        );
    }

    public function testGetRoutinesOfASchemaWithoutRoutinesIsEmpty(): void
    {
        self::assertSame([], $this->connection->getRoutines(self::schema()));
    }

    public function testGetRoutineDescribesTheFunction(): void
    {
        $this->create(
            "CREATE FUNCTION add_numbers(a integer, \"The b\" integer DEFAULT 2) RETURNS integer
                LANGUAGE sql IMMUTABLE STRICT SECURITY DEFINER COST 0.5 AS 'SELECT 1';
            COMMENT ON FUNCTION add_numbers IS 'Adds <two> numbers'",
        );

        $listed = $this->routine('add_numbers');
        $routine = $this->connection->getRoutine($listed->Oid);

        self::assertNotNull($routine);
        self::assertEquals($listed, $routine);
        self::assertSame(self::schema(), $routine->Signature->Schema);
        self::assertSame('add_numbers', $routine->Signature->Name);
        self::assertSame('integer, integer', $routine->Signature->ArgumentTypes);
        self::assertSame('a integer, "The b" integer DEFAULT 2', $routine->Signature->Arguments);
        self::assertSame('IN integer, IN integer', $routine->Signature->IdentityArguments);
        self::assertSame('integer', $routine->Returns);
        self::assertSame('Adds <two> numbers', $routine->Comment);
        self::assertSame('sql', $routine->Implementation->Language);
        self::assertSame('SELECT 1', $routine->Implementation->Source);
        self::assertSame('', $routine->Implementation->ObjectFile);
        self::assertSame(Volatility::Immutable, $routine->Attributes->Volatility);
        self::assertTrue($routine->Attributes->IsStrict);
        self::assertTrue($routine->Attributes->IsSecurityDefiner);
        self::assertSame(0.5, $routine->Attributes->ExecutionCost);
        self::assertSame(0.0, $routine->Attributes->ResultRows);
    }

    #[TestWith(['STABLE', Volatility::Stable])]
    #[TestWith(['VOLATILE', Volatility::Volatile])]
    public function testGetRoutineTellsTheVolatility(string $keyword, Volatility $volatility): void
    {
        $this->create("CREATE FUNCTION one() RETURNS integer LANGUAGE sql {$keyword} AS 'SELECT 1'");

        self::assertSame($volatility, $this->routine('one')->Attributes->Volatility);
    }

    #[TestWith(['FUNCTION', 'RETURNS SETOF integer', 'SETOF integer'])]
    #[TestWith(['FUNCTION', 'RETURNS TABLE (id integer, name text)', 'TABLE(id integer, name text)'])]
    #[TestWith(['PROCEDURE', '', ''])]
    public function testGetRoutineTellsWhatItReturns(string $kind, string $returns, string $expected): void
    {
        $this->create("CREATE {$kind} result() {$returns} LANGUAGE plpgsql AS 'BEGIN END'");

        self::assertSame($expected, $this->routine('result')->Returns);
    }

    public function testGetRoutineTellsTheLibraryAndTheSymbolOfACFunction(): void
    {
        $this->create(
            "CREATE FUNCTION handler() RETURNS language_handler
                LANGUAGE c AS '\$libdir/plpgsql', 'plpgsql_call_handler'",
        );

        $implementation = $this->routine('handler')->Implementation;

        self::assertSame('c', $implementation->Language);
        self::assertSame('$libdir/plpgsql', $implementation->ObjectFile);
        self::assertSame('plpgsql_call_handler', $implementation->Source);
    }

    public function testGetRoutineGivesABodyInStandardSqlWithoutTheStatementAroundIt(): void
    {
        // PostgreSQL stores such a body parsed, and not as text in prosrc. It writes the body back with parentheses.
        $this->create('CREATE FUNCTION add_one(a integer) RETURNS integer RETURN a + 1');

        self::assertSame('RETURN (a + 1)', $this->routine('add_one')->Implementation->Source);
    }

    public function testGetRoutineReadsTheCodeOnAServerWithoutBodiesInStandardSql(): void
    {
        $this->create(
            "CREATE FUNCTION one() RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE PROCEDURE two() LANGUAGE sql AS 'SELECT 2'",
        );
        $this->hideTheFunctionForBodiesInStandardSql();

        self::assertSame('SELECT 1', $this->routine('one')->Implementation->Source);
        self::assertSame('SELECT 2', $this->routine('two')->Implementation->Source);
    }

    #[TestWith(['RETURN 1'])]
    #[TestWith(['BEGIN ATOMIC SELECT 1; END'])]
    public function testGetRoutineReadsTextThatLooksLikeABodyInStandardSqlOnAServerWithoutThem(string $source): void
    {
        // PostgreSQL refuses this text as code, unless it is told not to look.
        $this->create(
            "SET LOCAL check_function_bodies = off;
            CREATE FUNCTION one() RETURNS integer LANGUAGE sql AS '{$source}'",
        );
        $this->hideTheFunctionForBodiesInStandardSql();
        $routine = $this->routine('one');

        self::assertSame($source, $routine->Implementation->Source);
        self::assertEquals($routine, $this->connection->getRoutine($routine->Oid));
    }

    public function testGetRoutineTellsAnOwnerThatCannotLogIn(): void
    {
        // The legacy list took the owner from pg_user, which leaves out these roles.
        $owner = TestEnvironment::perThread('ppa_test_routine_owner');
        $this->create(
            "CREATE ROLE \"{$owner}\" NOLOGIN;
            CREATE FUNCTION one() RETURNS integer LANGUAGE sql AS 'SELECT 1';
            ALTER FUNCTION one() OWNER TO \"{$owner}\"",
        );

        self::assertSame($owner, $this->routine('one')->Owner);
    }

    public function testGetRoutineIsNullForARoutineThatDoesNotExist(): void
    {
        $this->create("CREATE FUNCTION one() RETURNS integer LANGUAGE sql AS 'SELECT 1'");
        $routine = $this->routine('one');
        $this->connection->dropRoutines([$routine]);

        self::assertNull($this->connection->getRoutine($routine->Oid));
    }

    public function testGetRoutineIsNullForAnAggregate(): void
    {
        $this->create('CREATE AGGREGATE highest(integer) (SFUNC = int4larger, STYPE = integer)');
        $statement = $this->connection->query(
            "SELECT oid::bigint FROM pg_proc WHERE proname = 'highest' AND prokind = 'a'",
        );
        self::assertNotFalse($statement);
        $oid = $statement->fetchColumn();
        self::assertIsInt($oid);

        self::assertNull($this->connection->getRoutine($oid));
    }

    public function testDropRoutinesDropsOnlyTheGivenOnes(): void
    {
        $this->create(
            "CREATE FUNCTION total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE FUNCTION total(a bigint DEFAULT 1) RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE FUNCTION \"My \"\"total\"\"\"(\"The a\" integer) RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE PROCEDURE refresh() LANGUAGE sql AS 'SELECT 1'",
        );

        $this->connection->dropRoutines([
            $this->routine('refresh'),
            $this->routine('My "total"'),
            $this->routine('total', 'bigint'),
        ]);

        self::assertSame(['total (integer)'], $this->signatures());
    }

    public function testDropRoutinesTellsProceduresApartThatDifferInAnOutputArgument(): void
    {
        // PostgreSQL finds both of them for the types alone: "routine name is not unique".
        $this->create(
            "CREATE PROCEDURE refresh(a integer, OUT b integer) LANGUAGE plpgsql AS 'BEGIN b := a; END';
            CREATE PROCEDURE refresh(a integer, b integer) LANGUAGE plpgsql AS 'BEGIN END'",
        );

        $this->connection->dropRoutines([$this->routine('refresh', 'integer, integer')]);

        self::assertSame(['refresh (integer)'], $this->signatures());
    }

    /**
     * @param non-empty-list<string> $argumentTypes Of the routines to drop.
     * @param list<string> $signaturesLeft
     */
    #[TestWith([['integer, integer'], ['total (integer)']])]
    #[TestWith([['integer'], ['total (integer, integer)']])]
    #[TestWith([['integer, integer', 'integer'], []])]
    public function testDropRoutinesTellsAFunctionFromAProcedureWithItsName(
        array $argumentTypes,
        array $signaturesLeft,
    ): void {
        // Without a mode before the types of the function, PostgreSQL finds both: "routine name is not unique".
        $this->create(
            "CREATE FUNCTION total(a integer, b integer) RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE PROCEDURE total(a integer, OUT b integer) LANGUAGE sql AS 'SELECT 1'",
        );

        $this->connection->dropRoutines(
            array_map(fn (string $types): Routine => $this->routine('total', $types), $argumentTypes),
        );

        self::assertSame($signaturesLeft, $this->signatures());
    }

    #[TestWith(['FUNCTION sample() RETURNS integer'])]
    #[TestWith(['FUNCTION sample(a integer) RETURNS TABLE (b integer)'])]
    #[TestWith(['FUNCTION sample(INOUT a integer, OUT b text)'])]
    #[TestWith(['FUNCTION sample(a integer, VARIADIC b text[]) RETURNS integer'])]
    #[TestWith(['FUNCTION sample(a "x, y", b "x, y"[]) RETURNS integer'])]
    #[TestWith(['PROCEDURE sample()'])]
    #[TestWith(['PROCEDURE sample(OUT a integer)'])]
    #[TestWith(['PROCEDURE sample(INOUT a integer, OUT b text)'])]
    #[TestWith(['PROCEDURE sample(a integer, VARIADIC b text[])'])]
    public function testDropRoutinesDropsARoutineWithAnyArguments(string $declaration): void
    {
        $this->create("CREATE TYPE \"x, y\" AS (x integer, y integer)");
        $this->create("CREATE {$declaration} LANGUAGE plpgsql AS 'BEGIN END'");
        $routine = $this->routine('sample');
        $this->create("CREATE FUNCTION sample(a date) RETURNS integer LANGUAGE sql AS 'SELECT 1'");

        $this->connection->dropRoutines([$routine]);

        self::assertSame(['sample (date)'], $this->signatures());
    }

    public function testDropRoutinesDropsRoutinesThatDependOnEachOther(): void
    {
        $this->createAFunctionThatDependsOnAnother();

        $this->connection->dropRoutines([$this->routine('base'), $this->routine('dependent')]);

        self::assertSame([], $this->signatures());
    }

    public function testDropRoutinesDropsNoneIfAnotherObjectDependsOnOneOfThem(): void
    {
        $this->createAFunctionThatDependsOnAnother();
        $this->create("CREATE FUNCTION alone() RETURNS integer LANGUAGE sql AS 'SELECT 1'");
        $this->connection->exec('SAVEPOINT before_the_drop');

        try {
            $this->connection->dropRoutines([$this->routine('alone'), $this->routine('base')]);
            self::fail('Expected PostgreSQL to refuse the drop.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_DEPENDENT_OBJECTS, $e->getCode());
        }

        // Without the transaction of the test, PostgreSQL undoes the failed statement itself.
        $this->connection->exec('ROLLBACK TO before_the_drop');
        self::assertSame(['alone ()', 'base ()', 'dependent (integer)'], $this->signatures());
    }

    public function testDropRoutinesWithCascadeDropsWhatDependsOnThem(): void
    {
        $this->createAFunctionThatDependsOnAnother();

        $this->connection->dropRoutines([$this->routine('base')], cascade: true);

        self::assertSame([], $this->signatures());
    }

    #[\Override]
    protected function setUp(): void
    {
        RunningServer::logIn();
        $this->connection = RunningServer::connection();
        $this->connection->beginTransaction();
        $this->connection->exec('CREATE SCHEMA ' . self::quotedSchema());
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $_SESSION = [];
    }

    /**
     * Runs the SQL in the schema of the test.
     */
    private function create(string $sql): void
    {
        $this->connection->exec('SET LOCAL search_path TO ' . self::quotedSchema());
        $this->connection->exec($sql);
        // The pages leave the search path as it is.
        $this->connection->exec('SET LOCAL search_path TO DEFAULT');
    }

    private function createAFunctionThatDependsOnAnother(): void
    {
        $this->create(
            "CREATE FUNCTION base() RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE FUNCTION dependent(a integer DEFAULT base()) RETURNS integer LANGUAGE sql AS 'SELECT 1'",
        );
    }

    /**
     * Makes the server look like one before PostgreSQL 14, which does not have this function. The rollback gives it its
     * name back.
     */
    private function hideTheFunctionForBodiesInStandardSql(): void
    {
        $this->connection->exec('ALTER FUNCTION pg_catalog.pg_get_function_sqlbody(oid) RENAME TO ppa_test_renamed');
    }

    private function routine(string $name, ?string $argumentTypes = null): Routine
    {
        foreach ($this->connection->getRoutines(self::schema()) as $routine) {
            if (
                $routine->Signature->Name === $name
                && (is_null($argumentTypes) || $routine->Signature->ArgumentTypes === $argumentTypes)
            ) {
                return $routine;
            }
        }

        self::fail("No routine \"{$name}\" in the schema.");
    }

    /**
     * @return list<string>
     */
    private function signatures(): array
    {
        return array_map(
            static fn (Routine $routine): string => (string)$routine->Signature,
            $this->connection->getRoutines(self::schema()),
        );
    }

    private static function quotedSchema(): string
    {
        return '"' . str_replace('"', '""', self::schema()) . '"';
    }

    /**
     * The quotes show that the name of the schema is quoted in the SQL.
     */
    private static function schema(): string
    {
        return TestEnvironment::perThread('ppa_test_"routines"');
    }
}
