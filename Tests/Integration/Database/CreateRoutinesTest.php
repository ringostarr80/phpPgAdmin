<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Implementation, Options, Signature, Volatility};
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{RunningServer, TestEnvironment};

/**
 * Unlike RoutinesTest, without a transaction around each test, as creating a routine opens one itself.
 */
#[CoversClass(PhpPgAdminConnection::class)]
final class CreateRoutinesTest extends TestCase
{
    /**
     * The SQLSTATE of several commands in a statement that takes only one, and of two strings without an operator or a
     * comma between them (syntax_error).
     */
    private const SQLSTATE_SYNTAX_ERROR = '42601';

    /**
     * The SQLSTATE of a type that does not exist (undefined_object).
     */
    private const SQLSTATE_UNDEFINED_OBJECT = '42704';

    private PhpPgAdminConnection $connection;

    public function testCreateFunctionCreatesTheFunctionWithItsAttributesAndComment(): void
    {
        $this->connection->createFunction(
            signature: $this->signature('My "numbers"', 'a integer, b integer DEFAULT 2'),
            returns: 'SETOF integer',
            implementation: new Implementation('sql', 'SELECT a + b'),
            options: new Options(
                volatility: Volatility::Immutable,
                isStrict: true,
                isSecurityDefiner: true,
                executionCost: 0.5,
                resultRows: 20.0,
            ),
            comment: 'Adds <two> numbers',
        );

        $routine = $this->routine('My "numbers"');

        self::assertSame('a integer, b integer DEFAULT 2', $routine->Signature->Arguments);
        self::assertSame('SETOF integer', $routine->Returns);
        self::assertSame('sql', $routine->Implementation->Language);
        self::assertSame('SELECT a + b', $routine->Implementation->Source);
        self::assertSame(Volatility::Immutable, $routine->Attributes->Volatility);
        self::assertTrue($routine->Attributes->IsStrict);
        self::assertTrue($routine->Attributes->IsSecurityDefiner);
        self::assertSame(0.5, $routine->Attributes->ExecutionCost);
        self::assertSame(20.0, $routine->Attributes->ResultRows);
        self::assertSame('Adds <two> numbers', $routine->Comment);
    }

    public function testCreateFunctionWithTheDefaultOptionsLeavesTheDefaultsOfPostgreSql(): void
    {
        $this->connection->createFunction(
            signature: $this->signature('one'),
            returns: 'integer',
            implementation: new Implementation('sql', 'SELECT 1'),
            options: new Options(),
        );

        $routine = $this->routine('one');

        self::assertSame(Volatility::Volatile, $routine->Attributes->Volatility);
        self::assertFalse($routine->Attributes->IsStrict);
        self::assertFalse($routine->Attributes->IsSecurityDefiner);
        self::assertSame(100.0, $routine->Attributes->ExecutionCost, 'The default cost of SQL functions.');
        self::assertSame(0.0, $routine->Attributes->ResultRows);
        self::assertSame('', $routine->Comment);
    }

    public function testCreateFunctionTakesTheLargestCostAndRowsThatPostgreSqlCanStore(): void
    {
        $this->connection->createFunction(
            signature: $this->signature('one'),
            returns: 'SETOF integer',
            implementation: new Implementation('sql', 'SELECT 1'),
            options: new Options(executionCost: 3.402_823_5e38, resultRows: 3.402_823_5e38),
        );

        $attributes = $this->routine('one')->Attributes;

        self::assertSame([3.402_823_5e38, 3.402_823_5e38], [$attributes->ExecutionCost, $attributes->ResultRows]);
    }

    #[TestWith([1e39, null, 'COST must be at most 3.4028235E+38.'])]
    #[TestWith([null, 1e39, 'ROWS must be at most 3.4028235E+38.'])]
    public function testCreateFunctionRejectsACostOrRowsThatPostgreSqlWouldStoreAsInfinity(
        ?float $cost,
        ?float $rows,
        string $expectedMessage,
    ): void {
        $message = '';

        try {
            $this->connection->createFunction(
                signature: $this->signature('one'),
                returns: 'SETOF integer',
                implementation: new Implementation('sql', 'SELECT 1'),
                options: new Options(executionCost: $cost, resultRows: $rows),
            );
        } catch (\UnexpectedValueException $e) {
            $message = $e->getMessage();
        }

        self::assertSame($expectedMessage, $message);
        self::assertSame([], $this->connection->getRoutines(self::schema()));
    }

    #[TestWith(['a integer', 'TABLE(x integer)', 'TABLE(x integer)'])]
    #[TestWith(['a integer, OUT b integer', '', 'integer'])]
    public function testCreateFunctionReturnsTheGivenTypeOrThatOfTheOutputArguments(
        string $arguments,
        string $returns,
        string $expected,
    ): void {
        $this->connection->createFunction(
            signature: $this->signature('result', $arguments),
            returns: $returns,
            implementation: new Implementation('sql', 'SELECT a'),
            options: new Options(),
        );

        self::assertSame($expected, $this->routine('result')->Returns);
    }

    #[TestWith(['RETURN a + 1', 'RETURN (a + 1)'])]
    #[TestWith(["\n  return a + 1", 'RETURN (a + 1)'])]
    #[TestWith(["BEGIN ATOMIC\n  SELECT a + 1;\nEND", "BEGIN ATOMIC\n SELECT (a + 1);\nEND"])]
    #[TestWith(["-- The next number\n--\nRETURN a + 1", 'RETURN (a + 1)'])]
    #[TestWith(["/***\n * The next /* or last */ number\n ***/RETURN a + 1", 'RETURN (a + 1)'])]
    #[TestWith(["BEGIN/* all */ATOMIC -- or none\n  SELECT a + 1;\nEND", "BEGIN ATOMIC\n SELECT (a + 1);\nEND"])]
    #[TestWith(['RETURN a + 1;', 'RETURN (a + 1)'])]
    public function testCreateFunctionTakesABodyInStandardSqlAsItIs(string $source, string $expected): void
    {
        $this->connection->createFunction(
            signature: $this->signature('add_one', 'a integer'),
            returns: 'integer',
            implementation: new Implementation('sql', $source),
            options: new Options(),
        );

        // PostgreSQL stores such a body parsed, and writes it back in its own way.
        self::assertSame($expected, $this->routine('add_one')->Implementation->Source);
    }

    /**
     * PDO would take the operator and the end of the slice for placeholders.
     */
    #[TestWith(["RETURN j ? 'a'", 'boolean', "RETURN (j ? 'a'::text)"])]
    #[TestWith(['RETURN n[:a]', 'integer[]', 'RETURN (n)[:a]'])]
    #[TestWith(["RETURN '\\' || \$\$ :a? \$\$", 'text', "RETURN ('\\'::text || ' :a? '::text)"])]
    public function testCreateFunctionTakesABodyInStandardSqlThatHasTheCharactersOfPlaceholders(
        string $source,
        string $returns,
        string $expected,
    ): void {
        $this->connection->createFunction(
            signature: $this->signature('placeholders', 'j jsonb, n integer[], a integer'),
            returns: $returns,
            implementation: new Implementation('sql', $source),
            options: new Options(),
        );

        self::assertSame($expected, $this->routine('placeholders')->Implementation->Source);
    }

    #[TestWith(["'a'\n'b\\'", 'ab\\'])]
    #[TestWith(["'a' -- it's\n -- one string\n 'b\\' || ':a?'", 'ab\\:a?'])]
    #[TestWith(["E'a'\n'b\\'c\\\\' || ':a?'", "ab'c\\:a?"])]
    #[TestWith(["E'\\x4'\n'1'", "\x041"])]
    #[TestWith(["U&'\\0061'\n'\\0062\\\\'", 'ab\\'])]
    #[TestWith(["U&'\\0061' UESCAPE '\\' || ':a?'", 'a:a?'])]
    #[TestWith(["U&'\\0061' UESCAPE /* it's the default */ '\\' || ':a?'", 'a:a?'])]
    #[TestWith(["U&'!0061\\' UESCAPE '!' || ':a??'", 'a\\:a??'])]
    #[TestWith(["(SELECT U&\"a\\\" UESCAPE '!' || ':a??' FROM (SELECT 'b') AS t (\"a\\\"))", 'b:a??'])]
    #[TestWith(["N'a\\' || ':a?'", 'a\\:a?'])]
    public function testCreateFunctionKeepsTheStringsOfABodyInStandardSql(string $strings, string $expected): void
    {
        $this->connection->createFunction(
            signature: $this->signature('greeting'),
            returns: 'text',
            implementation: new Implementation('sql', "RETURN {$strings}"),
            options: new Options(),
        );

        $statement = $this->connection->query('SELECT ' . self::quotedSchema() . '.greeting()');

        self::assertNotFalse($statement);
        self::assertSame($expected, $statement->fetchColumn());
    }

    /**
     * Joined, they would be a valid body, but not the one that the user meant.
     */
    #[TestWith(["'a', 'b' /* second */\n 'c'"])]
    #[TestWith(["\$\$a\$\$\n 'b'"])]
    #[TestWith(["\$\$a\$\$'b'"])]
    #[TestWith(["'a'\n \$\$b\$\$"])]
    #[TestWith(["'a'\$\$b\$\$"])]
    public function testCreateFunctionRefusesStringsWithoutACommaBetweenThem(string $strings): void
    {
        try {
            $this->connection->createFunction(
                signature: $this->signature('letters'),
                returns: 'text[]',
                implementation: new Implementation('sql', "RETURN ARRAY[{$strings}]"),
                options: new Options(),
            );
            self::fail('Expected PostgreSQL to refuse the strings.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_SYNTAX_ERROR, $e->getCode());
        }

        self::assertSame([], $this->connection->getRoutines(self::schema()));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCreateFunctionRefusesOtherCommandsAfterABodyInStandardSql(bool $isPreparingEmulated): void
    {
        // When PDO only emulates the preparing, it sends the statement as it is, with all its commands.
        $this->connection->setAttribute(\PDO::ATTR_EMULATE_PREPARES, $isPreparingEmulated);

        try {
            $this->connection->createFunction(
                signature: $this->signature('one'),
                returns: 'integer',
                implementation: new Implementation('sql', 'RETURN 1; COMMIT'),
                options: new Options(),
                comment: 'Never set',
            );
            self::fail('Expected PostgreSQL to refuse the second command.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_SYNTAX_ERROR, $e->getCode());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertSame([], $this->connection->getRoutines(self::schema()));
    }

    #[TestWith(["SELECT 'Return to sender'"])]
    #[TestWith(["-- Return to sender\nSELECT 'Hello'"])]
    #[TestWith(["/* A /* nested */ return to sender */ SELECT 'Hello'"])]
    public function testCreateFunctionQuotesCodeInSqlThatHasTheKeywordsOfABodyInStandardSqlLaterOn(
        string $source,
    ): void {
        $this->connection->createFunction(
            signature: $this->signature('greeting'),
            returns: 'text',
            implementation: new Implementation('sql', $source),
            options: new Options(),
        );

        self::assertSame($source, $this->routine('greeting')->Implementation->Source);
    }

    public function testCreateFunctionQuotesTheCodeOfOtherLanguagesThatStartsLikeABodyInStandardSql(): void
    {
        // Like PL/Python, the language takes any code, which it checks only when the function is called.
        $language = TestEnvironment::perThread('ppa_test_unchecked');
        $this->connection->exec("CREATE LANGUAGE \"{$language}\" HANDLER plpgsql_call_handler");

        try {
            $this->connection->createFunction(
                signature: $this->signature('answer'),
                returns: 'integer',
                implementation: new Implementation($language, 'return 42'),
                options: new Options(),
            );

            self::assertSame('return 42', $this->routine('answer')->Implementation->Source);
        } finally {
            $this->connection->exec("DROP LANGUAGE \"{$language}\" CASCADE");
        }
    }

    public function testCreateFunctionCreatesACFunctionWithItsLibraryAndSymbol(): void
    {
        $this->connection->createFunction(
            signature: $this->signature('handler'),
            returns: 'language_handler',
            implementation: new Implementation('c', 'plpgsql_call_handler', '$libdir/plpgsql'),
            options: new Options(),
        );

        $implementation = $this->routine('handler')->Implementation;

        self::assertSame('$libdir/plpgsql', $implementation->ObjectFile);
        self::assertSame('plpgsql_call_handler', $implementation->Source);
    }

    public function testCreateFunctionTakesTheNameOfACFunctionWithoutSymbolAsTheSymbol(): void
    {
        $this->connection->createFunction(
            signature: $this->signature('plpgsql_call_handler'),
            returns: 'language_handler',
            implementation: new Implementation('c', '', '$libdir/plpgsql'),
            options: new Options(),
        );

        self::assertSame('plpgsql_call_handler', $this->routine('plpgsql_call_handler')->Implementation->Source);
    }

    public function testCreateFunctionCreatesAnInternalWindowFunction(): void
    {
        $this->connection->createFunction(
            signature: $this->signature('position_in_window'),
            returns: 'bigint',
            implementation: new Implementation('internal', 'window_row_number'),
            options: new Options(isWindow: true),
        );

        $routine = $this->routine('position_in_window');

        self::assertSame('window_row_number', $routine->Implementation->Source);
        self::assertSame('w', $this->kind($routine), 'The kind of a window function.');
    }

    public function testCreateFunctionCommentsOnlyTheNewFunctionOfItsName(): void
    {
        $this->connection->exec(
            'CREATE FUNCTION ' . self::quotedSchema() . ".total(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'",
        );

        $this->connection->createFunction(
            signature: $this->signature('total', 'a bigint DEFAULT 1'),
            returns: 'bigint',
            implementation: new Implementation('sql', 'SELECT a'),
            options: new Options(),
            comment: 'Totals bigints',
        );

        self::assertSame('', $this->routine('total', 'integer')->Comment);
        self::assertSame('Totals bigints', $this->routine('total', 'bigint')->Comment);
    }

    public function testCreateFunctionCommentsTheFunctionThatHasAProcedureAsItsNamesake(): void
    {
        // With its OUT argument, the procedure has the same types as the function.
        $this->connection->exec(
            'CREATE PROCEDURE ' . self::quotedSchema() . ".total(a integer, OUT b integer) LANGUAGE sql AS 'SELECT 1'",
        );

        $this->connection->createFunction(
            signature: $this->signature('total', 'a integer, b integer'),
            returns: 'integer',
            implementation: new Implementation('sql', 'SELECT a + b'),
            options: new Options(),
            comment: 'Totals two integers',
        );

        self::assertSame('', $this->routine('total', 'integer')->Comment);
        self::assertSame('Totals two integers', $this->routine('total', 'integer, integer')->Comment);
    }

    #[TestWith(['public'])]
    #[TestWith([''])]
    public function testCreateFunctionFindsWhatItsCodeNamesInItsSchema(string $searchPath): void
    {
        $this->connection->exec('CREATE TABLE ' . self::quotedSchema() . '.accounts (id integer)');
        $this->connection->exec("SELECT pg_catalog.set_config('search_path', '{$searchPath}', false)");

        // PostgreSQL looks for the table when it creates the function.
        $this->connection->createFunction(
            signature: $this->signature('count_accounts'),
            returns: 'bigint',
            implementation: new Implementation('sql', 'SELECT count(*) FROM accounts'),
            options: new Options(),
        );

        self::assertSame('SELECT count(*) FROM accounts', $this->routine('count_accounts')->Implementation->Source);
        self::assertSame($searchPath, $this->searchPath(), 'Only the statement has the schema in the search path.');
    }

    public function testCreateProcedureFindsTheTypesOfItsArgumentsInItsSchemaFirst(): void
    {
        // The search path finds the type of the same name in another schema.
        $otherSchema = '"' . TestEnvironment::perThread('ppa_test_create_routines_other') . '"';
        $this->connection->exec(
            "CREATE SCHEMA {$otherSchema};
            CREATE TYPE {$otherSchema}.amount AS (total integer);
            CREATE TYPE " . self::quotedSchema() . ".amount AS (total integer);
            SET search_path = {$otherSchema}",
        );

        try {
            $this->connection->createProcedure(
                signature: $this->signature('book', 'a amount'),
                implementation: new Implementation('sql', 'SELECT a'),
                comment: 'Books an amount',
            );

            $routine = $this->routine('book');

            self::assertSame(self::quotedSchema() . '.amount', $routine->Signature->ArgumentTypes);
            self::assertSame('Books an amount', $routine->Comment);
        } finally {
            $this->connection->exec("DROP SCHEMA {$otherSchema} CASCADE");
        }
    }

    public function testCreateFunctionThatFailsLeavesTheConnectionOutOfTheTransaction(): void
    {
        try {
            $this->connection->createFunction(
                signature: $this->signature('broken'),
                returns: 'no_such_type',
                implementation: new Implementation('sql', 'SELECT 1'),
                options: new Options(),
                comment: 'Never set',
            );
            self::fail('Expected PostgreSQL to refuse the function.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_UNDEFINED_OBJECT, $e->getCode());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertSame([], $this->connection->getRoutines(self::schema()));
    }

    public function testCreateProcedureCreatesTheProcedureWithItsComment(): void
    {
        $this->connection->createProcedure(
            signature: $this->signature('refresh', 'a integer, b integer DEFAULT 2'),
            implementation: new Implementation('sql', 'SELECT a + b'),
            isSecurityDefiner: true,
            comment: 'Refreshes <all>',
        );

        $routine = $this->routine('refresh');

        self::assertSame('IN a integer, IN b integer DEFAULT 2', $routine->Signature->Arguments, 'With their modes.');
        self::assertSame('', $routine->Returns, 'Procedures return nothing.');
        self::assertSame('SELECT a + b', $routine->Implementation->Source);
        self::assertTrue($routine->Attributes->IsSecurityDefiner);
        self::assertSame('Refreshes <all>', $routine->Comment);
        self::assertSame('p', $this->kind($routine), 'The kind of a procedure.');
    }

    public function testCreateProcedureRunsWithThePrivilegesOfItsCallerByDefault(): void
    {
        $this->connection->createProcedure(
            signature: $this->signature('refresh'),
            implementation: new Implementation('sql', 'BEGIN ATOMIC SELECT 1; END'),
        );

        $routine = $this->routine('refresh');

        self::assertFalse($routine->Attributes->IsSecurityDefiner);
        self::assertSame("BEGIN ATOMIC\n SELECT 1;\nEND", $routine->Implementation->Source);
        self::assertSame('', $routine->Comment);
    }

    public function testCreateProcedureThatFailsLeavesTheConnectionOutOfTheTransaction(): void
    {
        try {
            $this->connection->createProcedure(
                signature: $this->signature('broken', 'a no_such_type'),
                implementation: new Implementation('sql', 'SELECT 1'),
            );
            self::fail('Expected PostgreSQL to refuse the procedure.');
        } catch (\PDOException $e) {
            self::assertSame(self::SQLSTATE_UNDEFINED_OBJECT, $e->getCode());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertSame([], $this->connection->getRoutines(self::schema()));
    }

    public function testGetTypeNamesNamesTheTypesAsSqlWritesThemWithoutArrays(): void
    {
        $this->connection->exec('CREATE TABLE ' . self::quotedSchema() . '.accounts (id integer)');

        $typeNames = $this->connection->getTypeNames(self::schema());

        foreach (['integer', 'character varying', 'trigger', 'void', 'accounts'] as $typeName) {
            self::assertContains($typeName, $typeNames);
        }

        foreach (['integer[]', '_int4', 'pg_class', 'information_schema.sql_identifier'] as $typeName) {
            self::assertNotContains($typeName, $typeNames);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCreateFunctionTakesTheNamesOfGetTypeNamesForTheSameTypes(bool $isOtherSchemaSearched): void
    {
        $otherSchema = TestEnvironment::perThread('ppa_test_create_routines_other');
        $searchPath = $isOtherSchemaSearched
            ? $otherSchema
            : '';
        $this->connection->exec(
            "CREATE SCHEMA {$otherSchema};
            CREATE TYPE {$otherSchema}.amount AS (total integer);
            CREATE TYPE {$otherSchema}.price AS (total integer);
            CREATE TYPE " . self::quotedSchema() . ".amount AS (total integer);
            SELECT pg_catalog.set_config('search_path', '{$searchPath}', false)",
        );
        $priceName = $isOtherSchemaSearched
            ? 'price'
            : "{$otherSchema}.price";
        // The suggested names, and the names with the schemas of the types that they are for.
        $typeNames = [
            "{$otherSchema}.amount" => "{$otherSchema}.amount",
            $priceName => "{$otherSchema}.price",
            'amount' => self::quotedSchema() . '.amount',
        ];

        try {
            $suggestedNames = $this->connection->getTypeNames(self::schema());

            self::assertSame($searchPath, $this->searchPath(), 'Only the query has the schema in the search path.');
            self::assertFalse($this->connection->inTransaction());

            foreach (array_keys($typeNames) as $position => $typeName) {
                self::assertContains($typeName, $suggestedNames);
                $this->connection->createFunction(
                    signature: $this->signature("returns_type_{$position}"),
                    returns: $typeName,
                    implementation: new Implementation('sql', 'SELECT 1'),
                    options: new Options(),
                );
            }

            // Without a search path, PostgreSQL names the types with their schemas.
            $this->connection->exec("SELECT pg_catalog.set_config('search_path', '', false)");

            foreach (array_values($typeNames) as $position => $qualifiedName) {
                self::assertSame($qualifiedName, $this->routine("returns_type_{$position}")->Returns);
            }
        } finally {
            $this->connection->exec("DROP SCHEMA {$otherSchema} CASCADE");
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        RunningServer::logIn();
        $this->connection = RunningServer::connection();
        $this->connection->exec('CREATE SCHEMA ' . self::quotedSchema());
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->exec('DROP SCHEMA ' . self::quotedSchema() . ' CASCADE');
        $_SESSION = [];
    }

    /**
     * 'f' for a function, 'p' for a procedure and 'w' for a window function.
     */
    private function kind(Routine $routine): mixed
    {
        $statement = $this->connection->prepare('SELECT prokind FROM pg_catalog.pg_proc WHERE oid = :oid');
        $statement->execute(['oid' => $routine->Oid]);

        return $statement->fetchColumn();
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

    private function searchPath(): mixed
    {
        $statement = $this->connection->prepare("SELECT pg_catalog.current_setting('search_path')");
        $statement->execute();

        return $statement->fetchColumn();
    }

    private function signature(string $name, string $arguments = ''): Signature
    {
        return new Signature(self::schema(), $name, arguments: $arguments);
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
        return TestEnvironment::perThread('ppa_test_"create_routines"');
    }
}
