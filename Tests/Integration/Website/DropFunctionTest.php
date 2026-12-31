<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\Session;
use PhpPgAdmin\Website\DropFunction;
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversClass(DropFunction::class)]
final class DropFunctionTest extends TestCase
{
    private const DATABASE = 'postgres';

    public function testThePageHasTheTopBarAndATrailToTheSchema(): void
    {
        $body = PageBody::of(DropFunction::class);

        $titles = array_map(
            static fn (\DOMElement $link): string => $link->getAttribute('title'),
            PageBody::query($body, './/div[@class="trail"]//a[@title and not(@class="help")]'),
        );
        self::assertSame(['Server', 'Database', 'Schema'], $titles);

        $sqlLink = PageBody::field($body, 'toplink_sql');
        parse_str((string)parse_url($sqlLink->getAttribute('href'), PHP_URL_QUERY), $parameters);
        self::assertSame(self::DATABASE, $parameters['database'] ?? null);
        self::assertSame(self::schema(), $parameters['schema'] ?? null);
    }

    public function testTheHeadingLinksToTheHelpOnDroppingAFunction(): void
    {
        $h2 = PageBody::onlyElement(PageBody::of(DropFunction::class), 'h2');

        self::assertSame('Drop', $h2->firstChild?->textContent);
        self::assertSame(
            'help.php?' . http_build_query(['help' => 'pg.function.drop', 'server' => RunningServer::id()]),
            PageBody::onlyElement($h2, 'a')->getAttribute('href'),
        );
    }

    public function testTheFormAsksWhetherToDropTheFunctionThatPostgreSqlKnowsByTheOid(): void
    {
        self::create("CREATE FUNCTION \"R&D <1>\"(a integer) RETURNS integer LANGUAGE sql AS 'SELECT 1'");
        $oid = (string)self::routine('R&D <1>')->Oid;
        $_GET['function_oid'] = $oid;

        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertSame(['Are you sure you want to drop the function "R&D <1> (integer)"?'], self::questions($form));
        // The URL of the page tells the database, the schema and the server.
        self::assertFalse($form->hasAttribute('action'));
        self::assertSame([['action', 'drop'], ['function_oid[]', $oid]], PageBody::hiddenFields($form));
    }

    public function testTheFormAsksForEachOfSeveralFunctionsOnce(): void
    {
        self::createTwoFunctions();
        $one = (string)self::routine('one')->Oid;
        $two = (string)self::routine('two')->Oid;
        $_GET['function_oid'] = ['', $two, 'none', $one, $two, ['nested']];

        $form = self::form();

        self::assertSame(
            [
                'Are you sure you want to drop the function "two ()"?',
                'Are you sure you want to drop the function "one ()"?',
            ],
            self::questions($form),
        );
        self::assertSame(
            [['action', 'drop'], ['function_oid[]', $two], ['function_oid[]', $one]],
            PageBody::hiddenFields($form),
        );
    }

    public function testTheFormOffersToDropWhatDependsOnTheFunction(): void
    {
        self::createTwoFunctions();
        $_GET['function_oid'] = (string)self::routine('one')->Oid;

        $form = self::form();
        $cascade = PageBody::field($form, 'cascade');

        self::assertSame('checkbox', $cascade->getAttribute('type'));
        self::assertSame('cascade', $cascade->getAttribute('name'));
        self::assertFalse($cascade->hasAttribute('checked'));
        self::assertSame('p', $cascade->parentElement?->tagName);

        $label = PageBody::onlyElement($form, 'label');
        self::assertSame('cascade', $label->getAttribute('for'));
        self::assertSame('CASCADE', $label->textContent);
        self::assertSame($cascade, $label->previousElementSibling);
    }

    public function testTheFormIsSentByTheDropButtonAndCancelLeadsBackToTheList(): void
    {
        self::createTwoFunctions();
        $_GET['function_oid'] = (string)self::routine('one')->Oid;

        $form = self::form();
        $submits = PageBody::query($form, './/input[@type="submit"]');

        self::assertCount(1, $submits);
        self::assertFalse($submits[0]->hasAttribute('name'));
        self::assertSame('Drop', $submits[0]->getAttribute('value'));

        $cancel = PageBody::onlyElement($form, 'a');

        self::assertSame('Cancel', $cancel->textContent);
        self::assertSame('button', $cancel->getAttribute('class'));
        self::assertSame(
            'functions.php?' . http_build_query([
                'database' => self::DATABASE,
                'schema' => self::schema(),
                'server' => RunningServer::id(),
                'subject' => 'schema',
            ]),
            $cancel->getAttribute('href'),
        );
        // A space that does not break keeps it apart from the Drop button.
        self::assertInstanceOf(\DOMEntityReference::class, $cancel->previousSibling);
        self::assertSame('nbsp', $cancel->previousSibling->nodeName);
    }

    public function testWithoutAFunctionThePageHasANoteInsteadOfTheForm(): void
    {
        $_GET['function_oid'] = self::oidOfADroppedFunction();

        $body = PageBody::of(DropFunction::class);

        self::assertSame(['No functions found.'], self::questions($body));
        self::assertCount(0, $body->getElementsByTagName('form'));
    }

    #[TestWith(['database'])]
    #[TestWith(['schema'])]
    public function testWithoutADatabaseOrASchemaThePageIsABadRequest(string $parameter): void
    {
        unset($_GET[$parameter]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage("Missing required parameter: {$parameter}");

        PageBody::of(DropFunction::class);
    }

    public function testTheFunctionsCheckedInTheListAreAskedAboutBeforeTheyAreDropped(): void
    {
        self::createTwoFunctions();
        $_POST['action'] = 'confirm_drop';
        $_POST['function_oid'] = [(string)self::routine('one')->Oid, (string)self::routine('two')->Oid];

        self::assertNull(PageRedirect::afterPost(DropFunction::class));
        self::assertSame(
            [
                'Are you sure you want to drop the function "one ()"?',
                'Are you sure you want to drop the function "two ()"?',
            ],
            self::questions(self::form()),
        );
        self::assertSame(['one ()', 'two ()'], self::signatures());
    }

    public function testDropWithoutACheckedFunctionLeadsToTheListWithAMessage(): void
    {
        $_POST['action'] = 'confirm_drop';

        self::assertSame(self::theList(), PageRedirect::afterPost(DropFunction::class));
        self::assertSame('You must specify at least one function to drop.', Session::consumeMessage());
    }

    #[TestWith([''])]
    #[TestWith([null])]
    public function testWithoutAnActionThePageDropsNoneAndLeadsToTheList(?string $action): void
    {
        self::createTwoFunctions();
        $_POST['action'] = $action;
        $_POST['function_oid'] = [(string)self::routine('one')->Oid];

        self::assertSame(self::theList(), PageRedirect::afterPost(DropFunction::class));
        self::assertSame('', Session::consumeMessage());
        self::assertSame(['one ()', 'two ()'], self::signatures());
    }

    public function testADropRemovesTheFunctionAndLeadsToTheListWithAMessage(): void
    {
        self::createTwoFunctions();
        $_GET['function_oid'] = (string)self::routine('one')->Oid;
        $_POST = PageBody::postedHiddenFields(self::form());

        $redirect = PageRedirect::afterPost(DropFunction::class);

        self::assertSame(['two ()'], self::signatures());
        self::assertSame(self::theList(), $redirect);
        self::assertSame('Function dropped.', Session::consumeMessage());
        self::assertTrue(Session::consumeBrowserReloadRequest(), 'The browser tree still shows the function.');
    }

    public function testADropOfSeveralFunctionsAndProceduresNamesEachInTheMessage(): void
    {
        self::createTwoFunctions();
        self::create("CREATE PROCEDURE refresh(a integer) LANGUAGE sql AS 'SELECT 1'");
        $_POST['function_oid'] = [(string)self::routine('refresh')->Oid, (string)self::routine('one')->Oid];

        $redirect = PageRedirect::afterPost(DropFunction::class);

        self::assertSame(['two ()'], self::signatures());
        self::assertSame(self::theList(), $redirect);
        self::assertSame("refresh (integer): Function dropped.\none (): Function dropped.", Session::consumeMessage());
    }

    public function testAFailedDropRemovesNoneAndLeadsToTheListWithTheErrorOfPostgreSql(): void
    {
        self::createTwoFunctions();
        self::createAViewThatNeedsTheFunctionOne();
        $_POST['function_oid'] = [(string)self::routine('two')->Oid, (string)self::routine('one')->Oid];

        $redirect = PageRedirect::afterPost(DropFunction::class);

        self::assertSame(['one ()', 'two ()'], self::signatures());
        self::assertSame(self::theList(), $redirect);
        // 2BP01: dependent_objects_still_exist. The text after it is in the language of the server.
        self::assertStringStartsWith('Function drop failed. - SQLSTATE[2BP01]: ', Session::consumeMessage());
        self::assertFalse(Session::consumeBrowserReloadRequest());
    }

    public function testADropWithCascadeRemovesWhatDependsOnTheFunction(): void
    {
        self::createTwoFunctions();
        self::createAViewThatNeedsTheFunctionOne();
        $_POST['cascade'] = 'on';
        $_POST['function_oid'] = [(string)self::routine('one')->Oid];

        $redirect = PageRedirect::afterPost(DropFunction::class);

        self::assertSame(['two ()'], self::signatures());
        self::assertSame(self::theList(), $redirect);
        self::assertSame('Function dropped.', Session::consumeMessage());
    }

    public function testCascadeInTheUrlDoesNotMakeUpForTheUncheckedCheckbox(): void
    {
        self::createTwoFunctions();
        self::createAViewThatNeedsTheFunctionOne();
        $_GET['cascade'] = 'on';
        $_GET['function_oid'] = (string)self::routine('one')->Oid;
        $_POST = PageBody::postedHiddenFields(self::form());

        $redirect = PageRedirect::afterPost(DropFunction::class);

        self::assertSame(['one ()', 'two ()'], self::signatures());
        self::assertSame(self::theList(), $redirect);
        // 2BP01: dependent_objects_still_exist.
        self::assertStringStartsWith('Function drop failed. - SQLSTATE[2BP01]: ', Session::consumeMessage());
    }

    public function testADropRemovesNoneIfOneOfTheFunctionsIsGone(): void
    {
        $droppedOid = self::oidOfADroppedFunction();
        self::createTwoFunctions();
        $_POST['function_oid'] = [(string)self::routine('one')->Oid, $droppedOid];

        $redirect = PageRedirect::afterPost(DropFunction::class);

        self::assertSame(['one ()', 'two ()'], self::signatures());
        self::assertSame(self::theList(), $redirect);
        self::assertSame('Function drop failed.', Session::consumeMessage());
    }

    public function testADropOfAFunctionThatIsGoneLeadsToTheListWithAMessage(): void
    {
        $_POST['function_oid'] = [self::oidOfADroppedFunction()];

        self::assertSame(self::theList(), PageRedirect::afterPost(DropFunction::class));
        self::assertSame('Function drop failed.', Session::consumeMessage());
    }

    public function testWithoutAFunctionOrADatabaseThePageShowsItselfAgain(): void
    {
        self::createTwoFunctions();

        self::assertNull(PageRedirect::afterPost(DropFunction::class));

        $_POST['function_oid'] = [(string)self::routine('one')->Oid];
        $_GET['database'] = '';

        self::assertNull(PageRedirect::afterPost(DropFunction::class));
        self::assertSame(['one ()', 'two ()'], self::signatures());
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'database' => self::DATABASE,
            'schema' => self::schema(),
            'server' => RunningServer::id(),
        ];
        // As the form of the page posts it. The tests that only show the page do not handle it.
        $_POST = ['action' => 'drop'];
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

    private static function createTwoFunctions(): void
    {
        self::create(
            "CREATE FUNCTION one() RETURNS integer LANGUAGE sql AS 'SELECT 1';
            CREATE FUNCTION two() RETURNS integer LANGUAGE sql AS 'SELECT 2'",
        );
    }

    private static function createAViewThatNeedsTheFunctionOne(): void
    {
        self::create('CREATE VIEW ones AS SELECT one() AS one');
    }

    private static function dropSchema(): void
    {
        self::connection()->exec(
            'SET client_min_messages TO warning; DROP SCHEMA IF EXISTS ' . self::quotedSchema() . ' CASCADE',
        );
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(PageBody::of(DropFunction::class), 'form');
    }

    private static function oidOfADroppedFunction(): string
    {
        self::create("CREATE FUNCTION gone() RETURNS integer LANGUAGE sql AS 'SELECT 1'");
        $routine = self::routine('gone');
        self::connection()->dropRoutines([$routine]);

        return (string)$routine->Oid;
    }

    /**
     * The texts of the paragraphs, but for the one of the checkbox.
     *
     * @return list<string>
     */
    private static function questions(\DOMElement $parent): array
    {
        return array_map(
            static fn (\DOMElement $question): string => $question->textContent,
            PageBody::query($parent, './p[not(input)]'),
        );
    }

    private static function quotedSchema(): string
    {
        return '"' . str_replace('"', '""', self::schema()) . '"';
    }

    private static function routine(string $name): Routine
    {
        foreach (self::connection()->getRoutines(self::schema()) as $routine) {
            if ($routine->Signature->Name === $name) {
                return $routine;
            }
        }

        self::fail("No routine \"{$name}\" in the schema.");
    }

    /**
     * With a control character and a line break, which a field of the form would lose or change.
     */
    private static function schema(): string
    {
        return TestEnvironment::perThread("ppa_test_\"drop\x1B\nfunction\"");
    }

    /**
     * @return list<string>
     */
    private static function signatures(): array
    {
        return array_map(
            static fn (Routine $routine): string => (string)$routine->Signature,
            self::connection()->getRoutines(self::schema()),
        );
    }

    /**
     * @return array{string, array<string, string>}
     */
    private static function theList(): array
    {
        return [
            'functions.php',
            [
                'database' => self::DATABASE,
                'schema' => self::schema(),
                'server' => RunningServer::id(),
                'subject' => 'schema',
            ],
        ];
    }
}
