<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Session;
use PhpPgAdmin\Website\Functions;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, RunningServer, TestEnvironment};

#[CoversMethod(Functions::class, 'buildHtmlBody')]
final class FunctionsTest extends TestCase
{
    private const DATABASE = 'postgres';

    public function testThePageHasTheTopBarATrailToTheSchemaAndTheSchemaTabs(): void
    {
        $body = PageBody::of(Functions::class);

        $titles = array_map(
            static fn (\DOMElement $link): string => $link->getAttribute('title'),
            PageBody::query($body, './/div[@class="trail"]//a[@title and not(@class="help")]'),
        );
        self::assertSame(['Server', 'Database', 'Schema'], $titles);

        $sqlLink = PageBody::field($body, 'toplink_sql');
        parse_str((string)parse_url($sqlLink->getAttribute('href'), PHP_URL_QUERY), $parameters);
        self::assertSame(self::DATABASE, $parameters['database'] ?? null);
        self::assertSame(self::schema(), $parameters['schema'] ?? null);

        $activeTabs = PageBody::query(
            $body,
            './/table[@class="tabs"]//td[contains(@class, "active")]//span[@class="label"]',
        );
        self::assertSame(
            ['Functions'],
            array_map(static fn (\DOMElement $span): string => $span->textContent, $activeTabs),
        );
    }

    public function testThePageListsTheFunctionsAndProceduresOfTheSchema(): void
    {
        self::create(
            "CREATE FUNCTION two() RETURNS integer LANGUAGE sql AS 'SELECT 2';
            CREATE PROCEDURE one(a integer) LANGUAGE sql AS 'SELECT 1'",
        );

        $form = PageBody::onlyElement(PageBody::of(Functions::class), 'form');

        self::assertSame(
            ['one (integer)', 'two ()'],
            array_map(
                static fn (\DOMElement $a): string => $a->textContent,
                PageBody::query($form, './table[1]/tbody/tr/td[2]/a'),
            ),
        );
        self::assertSame(
            'drop_function.php?' . http_build_query([
                'database' => self::DATABASE,
                'schema' => self::schema(),
                'server' => RunningServer::id(),
            ]),
            $form->getAttribute('action'),
        );
    }

    public function testWithoutFunctionsThePageHasANoteInsteadOfTheList(): void
    {
        $body = PageBody::of(Functions::class);

        self::assertCount(0, $body->getElementsByTagName('form'));
        self::assertCount(1, PageBody::query($body, './p[text()="No functions found."]'));
    }

    public function testThePageShowsTheStoredMessageOnce(): void
    {
        Session::storeMessage("one (): Function dropped.\ntwo (): Function dropped.");

        $body = PageBody::of(Functions::class);

        self::assertSame(['one (): Function dropped.two (): Function dropped.'], PageBody::messages($body));
        self::assertCount(1, PageBody::query($body, './/p[@class="message"]/br'));
        self::assertSame([], PageBody::messages(PageBody::of(Functions::class)));
    }

    public function testWithoutAMessageThePageShowsNone(): void
    {
        self::assertSame([], PageBody::messages(PageBody::of(Functions::class)));
    }

    public function testTheLinksBelowTheListCreateFunctionsAndProcedures(): void
    {
        $body = PageBody::of(Functions::class);

        $createParams = [
            'action' => 'create',
            'database' => self::DATABASE,
            'schema' => self::schema(),
            'server' => RunningServer::id(),
        ];

        self::assertSame(
            [
                ['Create SQL/PL function', 'functions.php?' . http_build_query($createParams)],
                [
                    'Create internal function',
                    'functions.php?' . http_build_query([...$createParams, 'language' => 'internal']),
                ],
                ['Create C function', 'functions.php?' . http_build_query([...$createParams, 'language' => 'C'])],
                [
                    'Create procedure',
                    'functions.php?' . http_build_query([...$createParams, 'kind' => 'procedure']),
                ],
            ],
            array_map(
                static fn (\DOMElement $a): array => [$a->textContent, $a->getAttribute('href')],
                PageBody::query($body, './ul[@class="navlink"]/li/a'),
            ),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'database' => self::DATABASE,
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

    private static function dropSchema(): void
    {
        self::connection()->exec(
            'SET client_min_messages TO warning; DROP SCHEMA IF EXISTS ' . self::quotedSchema() . ' CASCADE',
        );
    }

    private static function quotedSchema(): string
    {
        return '"' . str_replace('"', '""', self::schema()) . '"';
    }

    private static function schema(): string
    {
        return TestEnvironment::perThread('ppa_test_"functions"');
    }
}
