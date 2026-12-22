<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Website\FunctionProperties;
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, RunningServer, TestEnvironment};

#[CoversMethod(FunctionProperties::class, 'buildHtmlBody')]
#[CoversMethod(FunctionProperties::class, 'routine')]
final class FunctionPropertiesTest extends TestCase
{
    private const DATABASE = 'postgres';

    /**
     * As the links to the page pass the name of the function, with the types of its arguments.
     */
    private const FUNCTION_SIGNATURE = 'add_numbers (integer, integer)';

    public function testTheSqlLinkOfTheTopBarOpensTheSqlWindowInTheSchema(): void
    {
        $sqlLink = PageBody::field(PageBody::of(FunctionProperties::class), 'toplink_sql');

        parse_str((string)parse_url($sqlLink->getAttribute('href'), PHP_URL_QUERY), $parameters);
        self::assertSame(self::DATABASE, $parameters['database'] ?? null);
        self::assertSame(self::schema(), $parameters['schema'] ?? null);
    }

    public function testThePageShowsTheCommentAndThePropertiesOfTheFunctionThatPostgreSqlKnowsByTheOid(): void
    {
        self::create(
            "CREATE FUNCTION add_numbers(a integer, b integer DEFAULT 2) RETURNS integer LANGUAGE sql
                AS 'SELECT a + b';
            COMMENT ON FUNCTION add_numbers(integer, integer) IS 'Adds <two> numbers'",
        );
        $_GET['function_oid'] = self::oid();

        $body = PageBody::of(FunctionProperties::class);

        self::assertSame(['Adds <two> numbers'], self::texts($body, './p[@class="comment"]'));
        // The comment comes first.
        self::assertCount(1, PageBody::query($body, './p[@class="comment"]/following-sibling::table[@style]'));
        self::assertSame(
            ['add_numbers', 'a integer, b integer DEFAULT 2', 'integer', 'sql'],
            self::texts($body, './table[@style]/tr[2]/td'),
        );
    }

    public function testWithoutACommentThePageShowsNone(): void
    {
        self::createAddNumbers();
        $_GET['function_oid'] = self::oid();

        $body = PageBody::of(FunctionProperties::class);

        self::assertSame([], PageBody::query($body, './p[@class="comment"]'));
        self::assertCount(1, PageBody::query($body, './table[@style]'));
    }

    public function testTheLinksBelowThePropertiesListAlterAndDropTheFunction(): void
    {
        self::createAddNumbers();
        $oid = self::oid();
        $_GET['function_oid'] = $oid;

        $body = PageBody::of(FunctionProperties::class);

        $schemaParams = [
            'database' => self::DATABASE,
            'schema' => self::schema(),
            'server' => RunningServer::id(),
        ];
        self::assertSame(
            [
                ['Show all functions', 'functions.php?' . http_build_query($schemaParams)],
                [
                    'Alter',
                    'functions.php?' . http_build_query([
                        'action' => 'edit',
                        'database' => self::DATABASE,
                        'function' => self::FUNCTION_SIGNATURE,
                        'function_oid' => $oid,
                        'schema' => self::schema(),
                        'server' => RunningServer::id(),
                    ]),
                ],
                [
                    'Drop',
                    'drop_function.php?' . http_build_query([
                        'database' => self::DATABASE,
                        'function_oid' => $oid,
                        'schema' => self::schema(),
                        'server' => RunningServer::id(),
                    ]),
                ],
            ],
            array_map(
                static fn (\DOMElement $a): array => [$a->textContent, $a->getAttribute('href')],
                PageBody::query($body, './ul[@class="navlink"]/li/a'),
            ),
        );
    }

    /**
     * 0 is the OID of no object.
     */
    #[TestWith(['0'])]
    #[TestWith(['add_numbers'])]
    #[TestWith([''])]
    public function testAnOidOfNoFunctionFindsNone(string $oid): void
    {
        $_GET['function_oid'] = $oid;

        $body = PageBody::of(FunctionProperties::class);

        self::assertSame(['No functions found.'], self::texts($body, './p'));
        self::assertSame([], PageBody::query($body, './table[@style]'));
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'database' => self::DATABASE,
            'function' => self::FUNCTION_SIGNATURE,
            'schema' => self::schema(),
            'server' => RunningServer::id(),
        ];
        $_POST = [];
        RunningServer::logIn();
        // The page connects on its own, so it would not see a schema in an open transaction of the test.
        self::dropSchema();
        self::connection()->exec('CREATE SCHEMA ' . self::quotedSchema());
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::dropSchema();

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    private static function connection(): PhpPgAdminConnection
    {
        return RunningServer::connection(self::DATABASE);
    }

    /**
     * Runs the SQL in the schema of the test.
     */
    private static function create(string $sql): void
    {
        self::connection()->exec('SET search_path TO ' . self::quotedSchema() . '; ' . $sql);
    }

    /**
     * A function without a comment.
     */
    private static function createAddNumbers(): void
    {
        self::create(
            "CREATE FUNCTION add_numbers(a integer, b integer) RETURNS integer LANGUAGE sql AS 'SELECT a + b'",
        );
    }

    private static function dropSchema(): void
    {
        self::connection()->exec(
            'SET client_min_messages TO warning; DROP SCHEMA IF EXISTS ' . self::quotedSchema() . ' CASCADE',
        );
    }

    /**
     * The OID of the only function in the schema.
     */
    private static function oid(): string
    {
        $routines = self::connection()->getRoutines(self::schema());

        self::assertCount(1, $routines);

        return (string)$routines[0]->Oid;
    }

    private static function quotedSchema(): string
    {
        return '"' . str_replace('"', '""', self::schema()) . '"';
    }

    private static function schema(): string
    {
        return TestEnvironment::perThread('ppa_test_"function_properties"');
    }

    /**
     * @return list<string>
     */
    private static function texts(\DOMElement $context, string $expression): array
    {
        return array_map(
            static fn (\DOMElement $element): string => $element->textContent,
            PageBody::query($context, $expression),
        );
    }
}
