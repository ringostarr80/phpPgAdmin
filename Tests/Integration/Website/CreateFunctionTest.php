<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\Volatility;
use PhpPgAdmin\Session;
use PhpPgAdmin\Website\CreateFunction;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{EventTriggerDatabase, PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversClass(CreateFunction::class)]
final class CreateFunctionTest extends TestCase
{
    private const DATABASE = 'postgres';

    public function testThePageHasTheTopBarAndATrailToTheSchema(): void
    {
        $body = PageBody::of(CreateFunction::class);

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

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('titles')]
    public function testTheHeadingNamesTheFormAndLinksToItsHelp(array $parameters, string $title, string $help): void
    {
        $_GET += $parameters;

        $h2 = PageBody::onlyElement(PageBody::of(CreateFunction::class), 'h2');

        self::assertSame($title, $h2->firstChild?->textContent);
        self::assertSame(
            'help.php?' . http_build_query(['help' => $help, 'server' => RunningServer::id()]),
            PageBody::onlyElement($h2, 'a')->getAttribute('href'),
        );
    }

    /**
     * @param array<string, string> $parameters
     * @param list<string> $headings
     * @param list<string> $requiredHeadings
     * @param list<string> $names
     */
    #[DataProvider('fields')]
    public function testTheFormHasTheFieldsOfItsKind(
        array $parameters,
        array $headings,
        array $requiredHeadings,
        array $names,
    ): void {
        $_GET += $parameters;

        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertFalse($form->hasAttribute('action'), 'The form posts to the URL of the page.');
        self::assertSame($headings, self::texts($form, './table/tbody/tr/th'));
        // Each row has a heading and a cell, with the classes of the legacy forms.
        self::assertSame(
            array_map(
                static fn (string $heading): string => in_array($heading, $requiredHeadings, true)
                    ? 'data left required'
                    : 'data left',
                $headings,
            ),
            self::attributes($form, './table/tbody/tr/th', 'class'),
        );
        self::assertSame(
            array_fill(0, count($headings), 'data1'),
            self::attributes($form, './table/tbody/tr/td', 'class'),
        );
        self::assertSame(
            $names,
            array_map(
                static fn (\DOMElement $field): string => $field->getAttribute('name'),
                PageBody::query($form, './/*[@name]'),
            ),
        );
    }

    #[TestWith(['C', 'c'])]
    #[TestWith(['internal', 'internal'])]
    public function testTheFormOfACOrInternalFunctionShowsItsLanguage(string $parameter, string $language): void
    {
        $_GET['language'] = $parameter;

        self::assertSame(
            [$language],
            self::texts(self::form(), './table/tbody/tr[th = "Programming language"]/td'),
        );
    }

    /**
     * @param array<string, string> $parameters
     */
    #[TestWith([[]])]
    #[TestWith([['kind' => 'procedure']])]
    public function testTheFormOffersTheLanguagesOfTheDatabaseButCAndInternalWithSqlChosen(array $parameters): void
    {
        $_GET += $parameters;
        $languages = array_values(array_diff(
            array_map(static fn ($language): string => $language->Name, self::connection()->getLanguages(all: true)),
            ['c', 'internal'],
        ));

        $form = self::form();

        self::assertContains('plpgsql', $languages);
        self::assertSame($languages, self::texts($form, './/select[@id="formLanguage"]/option'));
        self::assertSame(
            array_map(rawurlencode(...), $languages),
            self::values($form, './/select[@id="formLanguage"]/option'),
        );
        self::assertSame(['sql'], PageBody::selectedValues($form, 'formLanguage'));
        self::assertFalse(PageBody::field($form, 'formLanguage')->hasAttribute('multiple'));
    }

    public function testTheReturnedTypeSuggestsTheTypesOfTheDatabase(): void
    {
        self::connection()->exec('CREATE TABLE ' . self::quotedSchema() . '.accounts (id integer)');

        $form = self::form();
        $typeNames = self::values($form, './/datalist[@id="types"]/option');

        self::assertSame('types', PageBody::field($form, 'formReturns')->getAttribute('list'));
        self::assertSame(self::connection()->getTypeNames(self::schema()), $typeNames);
        self::assertContains('accounts', $typeNames, 'A type in the schema of the function needs no schema.');
    }

    public function testTheNameTakesAtMostTheLengthOfANameInPostgreSql(): void
    {
        self::assertSame('63', PageBody::field(self::form(), 'formFunction')->getAttribute('maxlength'));
    }

    #[TestWith(['formCost'])]
    #[TestWith(['formRows'])]
    public function testTheCostAndTheRowsAreNumbersThatAreNotNegative(string $name): void
    {
        $field = PageBody::field(self::form(), $name);

        self::assertSame(
            ['number', '0', 'any'],
            [$field->getAttribute('type'), $field->getAttribute('min'), $field->getAttribute('step')],
        );
    }

    public function testTheButtonsCreateOrCancel(): void
    {
        $buttons = PageBody::onlyElement(self::form(), 'p');

        self::assertSame(
            '<p><input type="submit" name="create" value="Create">&nbsp;'
                . '<input type="submit" name="cancel" value="Cancel" formnovalidate="formnovalidate"></p>',
            $buttons->ownerDocument?->saveHTML($buttons),
        );
    }

    #[TestWith(['formDefinition', '50', '20'])]
    #[TestWith(['formComment', '50', '3'])]
    public function testTheTextareasHaveTheSizeOfTheLegacyForm(string $id, string $columns, string $rows): void
    {
        $textarea = PageBody::field(self::form(), $id);

        self::assertSame([$columns, $rows], [$textarea->getAttribute('cols'), $textarea->getAttribute('rows')]);
    }

    #[TestWith(['internal'])]
    #[TestWith(['C'])]
    public function testTheFormOfACOrInternalFunctionHasAnUncheckedWindowCheckbox(string $language): void
    {
        $_GET['language'] = $language;

        $labels = PageBody::query(self::form(), './/label[input[@name="formWindow"]]');

        self::assertCount(1, $labels);
        self::assertSame('WINDOW', $labels[0]->textContent);
        $checkbox = PageBody::onlyElement($labels[0], 'input');
        self::assertSame('checkbox', $checkbox->getAttribute('type'));
        self::assertFalse($checkbox->hasAttribute('checked'));
    }

    /**
     * @param list<string> $values
     */
    #[TestWith(['formVolatility', ['VOLATILE', 'STABLE', 'IMMUTABLE']])]
    #[TestWith(['formNullInput', ['CALLED ON NULL INPUT', 'RETURNS NULL ON NULL INPUT']])]
    #[TestWith(['formSecurity', ['SECURITY INVOKER', 'SECURITY DEFINER']])]
    public function testTheAttributesOfferTheDefaultOfPostgreSqlFirst(string $name, array $values): void
    {
        $form = self::form();
        $options = ".//select[@id=\"{$name}\"]/option";

        self::assertSame($values, self::values($form, $options));
        self::assertSame($values, self::texts($form, $options));
        self::assertSame([], PageBody::selectedValues($form, $name));
    }

    public function testThePropertiesLabelLeadsToTheFirstSelect(): void
    {
        self::assertSame(['formVolatility'], self::labelTargets(self::form()));

        $_GET['kind'] = 'procedure';

        self::assertSame(['formSecurity'], self::labelTargets(self::form()));
    }

    /**
     * Otherwise, a link could fill the form with code that the user did not enter.
     *
     * @param array<string, string> $parameters
     */
    #[TestWith([[]])]
    #[TestWith([['language' => 'internal']])]
    #[TestWith([['language' => 'C']])]
    #[TestWith([['kind' => 'procedure']])]
    public function testTheFormShowsNoValuesOfTheUrl(array $parameters): void
    {
        $_GET += $parameters;
        $form = self::form();
        $_GET += self::fieldsInTheUrl();

        $formOfTheLink = self::form();

        self::assertSame(self::shownValues($form), self::shownValues($formOfTheLink));
    }

    public function testCancelLeadsToTheListWithoutCreatingAFunction(): void
    {
        self::postAFunction();
        $_POST['cancel'] = 'Cancel';

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        self::assertSame('', Session::consumeMessage());
        self::assertSame([], self::signatures());
    }

    public function testACancelInTheUrlDoesNotCancelACreate(): void
    {
        $_GET['cancel'] = 'Cancel';
        self::postAFunction();

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        self::assertSame('Function created.', Session::consumeMessage());
        self::assertCount(1, self::signatures());
    }

    public function testACreateLeadsToTheListWithAMessage(): void
    {
        self::postAFunction();

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        self::assertSame('Function created.', Session::consumeMessage());
    }

    public function testACreateHandsTheFieldsOnToPostgreSql(): void
    {
        self::postAFunction();
        $_POST += [
            'formComment' => 'Adds <two> numbers',
            'formCost' => '2.5',
            'formNullInput' => 'RETURNS NULL ON NULL INPUT',
            'formRows' => '20',
            'formSecurity' => 'SECURITY DEFINER',
            'formVolatility' => 'IMMUTABLE',
        ];
        $_POST['formLanguage'] = 'plpgsql';
        $_POST['formReturns'] = 'SETOF integer';
        $_POST['formDefinition'] = 'BEGIN RETURN NEXT a + b; END';

        PageRedirect::afterPost(CreateFunction::class);
        $routine = self::routine('add_numbers');

        self::assertSame('a integer, b integer DEFAULT 2', $routine->Signature->Arguments);
        self::assertSame('SETOF integer', $routine->Returns);
        self::assertSame(['plpgsql', 'BEGIN RETURN NEXT a + b; END'], [
            $routine->Implementation->Language,
            $routine->Implementation->Source,
        ]);
        self::assertSame('Adds <two> numbers', $routine->Comment);
        self::assertSame(Volatility::Immutable, $routine->Attributes->Volatility);
        self::assertTrue($routine->Attributes->IsStrict);
        self::assertTrue($routine->Attributes->IsSecurityDefiner);
        self::assertSame([2.5, 20.0], [$routine->Attributes->ExecutionCost, $routine->Attributes->ResultRows]);
    }

    #[TestWith(['function'])]
    #[TestWith(['procedure'])]
    public function testACreateStoresTheLineBreaksOfTheTextareasAsLineFeeds(string $kind): void
    {
        $_GET['kind'] = $kind;
        self::postAFunction();
        // Browsers post every line break of a textarea as CRLF.
        $_POST['formComment'] = "Adds\r\ntwo numbers";
        $_POST['formDefinition'] = "SELECT a\r\n  + b";

        PageRedirect::afterPost(CreateFunction::class);
        $routine = self::routine('add_numbers');

        self::assertSame("SELECT a\n  + b", $routine->Implementation->Source);
        self::assertSame("Adds\ntwo numbers", $routine->Comment);
    }

    /**
     * The form posts to the URL of the page, which can have more parameters than those that tell the kind of the
     * routine and the schema.
     */
    public function testACreateTakesNoValuesFromTheUrl(): void
    {
        $_GET += ['language' => 'internal', ...self::fieldsInTheUrl()];
        $_POST = [
            'formFunction' => 'process_id',
            'formLinkSymbol' => 'pg_backend_pid',
            'formReturns' => 'integer',
        ];

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        $routine = self::routine('process_id');

        self::assertSame('f', self::kind($routine));
        self::assertSame(['', 'integer', ''], [
            $routine->Signature->Arguments,
            $routine->Returns,
            $routine->Comment,
        ]);
        self::assertSame(Volatility::Volatile, $routine->Attributes->Volatility);
        self::assertFalse($routine->Attributes->IsStrict);
        self::assertFalse($routine->Attributes->IsSecurityDefiner);
        self::assertSame(1.0, $routine->Attributes->ExecutionCost);
    }

    #[TestWith(['formFunction', 'You must give a name for your function.'])]
    #[TestWith(['formDefinition', 'You must give a definition for your function.'])]
    public function testACreateMissesAFieldThatOnlyTheUrlHas(string $field, string $message): void
    {
        self::postAFunction();
        unset($_POST[$field]);
        $_GET += self::fieldsInTheUrl();

        self::assertNull(PageRedirect::afterPost(CreateFunction::class));
        self::assertSame([$message], PageBody::messages(PageBody::afterPost(CreateFunction::class)));
        self::assertSame([], self::signatures());
    }

    #[TestWith(['', ''])]
    #[TestWith(['NONSENSE', 'many'])]
    public function testACreateWithoutValidAttributesLeavesTheDefaultsOfPostgreSql(string $choice, string $number): void
    {
        self::postAFunction();
        $_POST += [
            'formCost' => $number,
            'formNullInput' => $choice,
            'formRows' => $number,
            'formSecurity' => $choice,
            'formVolatility' => $choice,
        ];
        $_POST['formReturns'] = 'SETOF integer';
        $_POST['formDefinition'] = 'SELECT a + b';

        PageRedirect::afterPost(CreateFunction::class);
        $attributes = self::routine('add_numbers')->Attributes;

        self::assertSame(Volatility::Volatile, $attributes->Volatility);
        self::assertFalse($attributes->IsStrict);
        self::assertFalse($attributes->IsSecurityDefiner);
        self::assertSame([100.0, 1_000.0], [$attributes->ExecutionCost, $attributes->ResultRows]);
    }

    public function testACreateHandsTheNameZeroOnToPostgreSql(): void
    {
        // PHP's empty() takes "0" for an empty string, PostgreSQL takes it as a name.
        self::postAFunction();
        $_POST['formFunction'] = '0';

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        self::assertSame(['0 (integer, integer)'], self::signatures());
    }

    #[TestWith(['internal'])]
    #[TestWith(['INTERNAL'])]
    public function testACreateOfAnInternalFunctionTakesTheLinkSymbolAndNoDefinition(string $parameter): void
    {
        $_GET['language'] = $parameter;
        $_POST = [
            'formArguments' => 'integer, integer',
            // The form of an internal function has no definition, and the language is not chosen.
            'formDefinition' => 'SELECT 1',
            'formFunction' => 'add_numbers',
            'formLanguage' => 'sql',
            'formLinkSymbol' => 'int4pl',
            'formObjectFile' => '$libdir/plpgsql',
            'formReturns' => 'integer',
        ];

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        $routine = self::routine('add_numbers');

        self::assertSame(['internal', 'int4pl', ''], [
            $routine->Implementation->Language,
            $routine->Implementation->Source,
            $routine->Implementation->ObjectFile,
        ]);
        self::assertSame('f', self::kind($routine));
    }

    public function testACreateOfACFunctionTakesTheObjectFileAndTheLinkSymbol(): void
    {
        $_GET['language'] = 'C';
        $_POST = [
            'formFunction' => 'handler',
            'formLinkSymbol' => 'plpgsql_call_handler',
            'formObjectFile' => '$libdir/plpgsql',
            'formReturns' => 'language_handler',
        ];

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        $implementation = self::routine('handler')->Implementation;

        self::assertSame(['c', 'plpgsql_call_handler', '$libdir/plpgsql'], [
            $implementation->Language,
            $implementation->Source,
            $implementation->ObjectFile,
        ]);
    }

    public function testACreateWithTheWindowCheckboxCreatesAWindowFunction(): void
    {
        $_GET['language'] = 'internal';
        $_POST = [
            'formFunction' => 'position_in_window',
            'formLinkSymbol' => 'window_row_number',
            'formReturns' => 'bigint',
            'formWindow' => 'on',
        ];

        PageRedirect::afterPost(CreateFunction::class);

        self::assertSame('w', self::kind(self::routine('position_in_window')));
    }

    public function testACreateOfAProcedureLeadsToTheListWithAMessage(): void
    {
        $_GET['kind'] = 'procedure';
        // A procedure takes neither a returned type nor attributes but the security, so the form has no fields for
        // them. The language is not fixed, even for a C function.
        $_GET['language'] = 'C';
        $_POST = [
            'formArguments' => 'a integer',
            'formComment' => 'Does <nothing>',
            'formDefinition' => 'SELECT a',
            'formFunction' => 'nothing',
            'formLanguage' => 'sql',
            'formReturns' => 'integer',
            'formSecurity' => 'SECURITY DEFINER',
            'formVolatility' => 'IMMUTABLE',
        ];

        self::assertSame(self::theList(), PageRedirect::afterPost(CreateFunction::class));
        self::assertSame('Procedure created.', Session::consumeMessage());
        $routine = self::routine('nothing');

        self::assertSame('p', self::kind($routine));
        self::assertSame(['IN a integer', ''], [$routine->Signature->Arguments, $routine->Returns]);
        self::assertSame(['sql', 'SELECT a'], [$routine->Implementation->Language, $routine->Implementation->Source]);
        self::assertSame('Does <nothing>', $routine->Comment);
        self::assertTrue($routine->Attributes->IsSecurityDefiner);
    }

    public function testACreateOfAProcedureRunsWithThePrivilegesOfItsCallerByDefault(): void
    {
        $_GET['kind'] = 'procedure';
        $_POST = ['formDefinition' => 'SELECT 1', 'formFunction' => 'nothing'];

        PageRedirect::afterPost(CreateFunction::class);

        self::assertFalse(self::routine('nothing')->Attributes->IsSecurityDefiner);
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('missingFields')]
    public function testWithoutANameOrADefinitionThePageSaysSoAndCreatesNothing(
        array $parameters,
        string $field,
        string $message,
    ): void {
        $_GET += $parameters;
        self::postAFunction();
        $_POST[$field] = '';

        self::assertNull(PageRedirect::afterPost(CreateFunction::class));
        self::assertSame([$message], PageBody::messages(PageBody::afterPost(CreateFunction::class)));
        self::assertSame([], self::signatures());
    }

    /**
     * @param array<string, string> $parameters
     * @param non-empty-string $message
     */
    #[TestWith([[], 'Function creation failed. - SQLSTATE[42703]'])]
    #[TestWith([['kind' => 'procedure'], 'Procedure creation failed. - SQLSTATE[42703]'])]
    public function testAfterAFailedCreateThePageShowsTheErrorOfPostgreSql(array $parameters, string $message): void
    {
        $_GET += $parameters;
        self::postAFunction();
        $_POST['formDefinition'] = 'SELECT missing_column';

        self::assertNull(PageRedirect::afterPost(CreateFunction::class));
        self::assertSame('', Session::consumeMessage());
        $messages = PageBody::messages(PageBody::afterPost(CreateFunction::class));

        self::assertCount(1, $messages);
        self::assertStringStartsWith($message, $messages[0]);
        self::assertSame([], self::signatures());
    }

    /**
     * The select has its values encoded. The error has the name of the language that PostgreSQL got.
     */
    #[TestWith(['function'])]
    #[TestWith(['procedure'])]
    public function testACreateDecodesTheChosenLanguage(string $kind): void
    {
        $_GET['kind'] = $kind;
        self::postAFunction();
        $language = "ppa_test_\x1Bmissing_100%25";
        $_POST['formLanguage'] = rawurlencode($language);

        $messages = PageBody::messages(PageBody::afterPost(CreateFunction::class));

        self::assertCount(1, $messages);
        self::assertStringContainsString("language \"{$language}\" does not exist", $messages[0]);
    }

    public function testACreateWithACostBeyondTheRangeOfPostgreSqlShowsAnErrorAndCreatesNothing(): void
    {
        self::postAFunction();
        $_POST['formCost'] = '1e39';

        self::assertNull(PageRedirect::afterPost(CreateFunction::class));
        self::assertSame(
            ['Function creation failed. - COST must be at most 3.4028235E+38.'],
            PageBody::messages(PageBody::afterPost(CreateFunction::class)),
        );
        self::assertSame([], self::signatures());
    }

    public function testACreateThatWouldLoseTheCommentShowsAnErrorAndCreatesNothing(): void
    {
        $database = EventTriggerDatabase::create(EventTriggerDatabase::RENAME_THE_FUNCTION);

        try {
            $_GET['database'] = EventTriggerDatabase::name();
            $_GET['schema'] = 'public';
            self::postAFunction();
            $_POST['formComment'] = 'Adds <two> numbers';

            self::assertNull(PageRedirect::afterPost(CreateFunction::class));
            self::assertSame(
                [
                    'Function creation failed. - Cannot tell which routine "add_numbers" is the new one, to set its '
                    . 'comment.',
                ],
                PageBody::messages(PageBody::afterPost(CreateFunction::class)),
            );
            self::assertSame([], RunningServer::connection(EventTriggerDatabase::name())->getRoutines('public'));
        } finally {
            $database->drop();
        }
    }

    public function testAfterAFailedCreateTheFormShowsTheEnteredValues(): void
    {
        self::postAFunction();
        $_POST += [
            'formComment' => 'Adds <two> numbers',
            'formCost' => '2.5',
            'formNullInput' => 'RETURNS NULL ON NULL INPUT',
            'formRows' => '20',
            'formSecurity' => 'SECURITY DEFINER',
            'formVolatility' => 'IMMUTABLE',
        ];
        $_POST['formLanguage'] = 'plpgsql';
        $_POST['formReturns'] = 'missing_type';

        $form = PageBody::onlyElement(PageBody::afterPost(CreateFunction::class), 'form');

        self::assertSame(
            [
                'add_numbers',
                'a integer, b integer DEFAULT 2',
                'missing_type',
                'SELECT a + b',
                'Adds <two> numbers',
                '2.5',
                '20',
            ],
            array_map(
                static fn (string $id): string => PageBody::fieldValue($form, $id),
                [
                    'formFunction',
                    'formArguments',
                    'formReturns',
                    'formDefinition',
                    'formComment',
                    'formCost',
                    'formRows',
                ],
            ),
        );

        foreach (
            [
                'formLanguage' => 'plpgsql',
                'formNullInput' => 'RETURNS NULL ON NULL INPUT',
                'formSecurity' => 'SECURITY DEFINER',
                'formVolatility' => 'IMMUTABLE',
            ] as $id => $value
        ) {
            self::assertSame([$value], PageBody::selectedValues($form, $id), $id);
        }
    }

    public function testAfterAFailedCreateTheFormOfACFunctionShowsTheEnteredLibraryAndWindowCheckbox(): void
    {
        $_GET['language'] = 'C';
        $_POST = [
            'formFunction' => 'handler',
            'formLinkSymbol' => 'missing_symbol',
            'formObjectFile' => '$libdir/plpgsql',
            'formReturns' => 'language_handler',
            'formWindow' => 'on',
        ];

        $form = PageBody::onlyElement(PageBody::afterPost(CreateFunction::class), 'form');

        self::assertSame('$libdir/plpgsql', PageBody::fieldValue($form, 'formObjectFile'));
        self::assertSame('missing_symbol', PageBody::fieldValue($form, 'formLinkSymbol'));
        self::assertSame(
            ['checked'],
            array_map(
                static fn (\DOMElement $checkbox): string => $checkbox->getAttribute('checked'),
                PageBody::query($form, './/input[@name="formWindow"]'),
            ),
        );
    }

    public function testWithoutALoginThePageShowsTheFormWithoutChoicesAndCreatesNothing(): void
    {
        self::postAFunction();
        $_SESSION = [];

        self::assertNull(PageRedirect::afterPost(CreateFunction::class));

        $form = self::form();

        self::assertSame([], self::values($form, './/select[@id="formLanguage"]/option'));
        self::assertSame([], self::values($form, './/datalist[@id="types"]/option'));

        RunningServer::logIn();
        self::assertSame([], self::signatures());
    }

    #[TestWith(['database'])]
    #[TestWith(['schema'])]
    public function testWithoutADatabaseOrASchemaThePageFails(string $parameter): void
    {
        $_GET[$parameter] = '';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Missing required parameter: {$parameter}");
        $this->expectExceptionCode(400);

        PageBody::of(CreateFunction::class);
    }

    #[TestWith(['database'])]
    #[TestWith(['schema'])]
    public function testWithoutADatabaseOrASchemaThePageCreatesNothing(string $parameter): void
    {
        self::postAFunction();
        unset($_GET[$parameter]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Missing required parameter: {$parameter}");

        PageRedirect::afterPost(CreateFunction::class);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function titles(): iterable
    {
        yield 'SQL/PL function' => [[], 'Create SQL/PL function', 'pg.function.create.pl'];
        yield 'another language' => [['language' => 'plpgsql'], 'Create SQL/PL function', 'pg.function.create.pl'];
        yield 'internal function' => [
            ['language' => 'internal'],
            'Create internal function',
            'pg.function.create.internal',
        ];
        // The list leads to the form of C functions with "C".
        yield 'C function' => [['language' => 'C'], 'Create C function', 'pg.function.create.c'];
        yield 'procedure' => [['kind' => 'procedure'], 'Create procedure', 'pg.procedure.create'];
        yield 'procedure in C' => [
            ['kind' => 'procedure', 'language' => 'C'],
            'Create procedure',
            'pg.procedure.create',
        ];
        yield 'another kind' => [['kind' => 'aggregate'], 'Create SQL/PL function', 'pg.function.create.pl'];
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>, list<string>, list<string>}>
     */
    public static function fields(): iterable
    {
        $start = ['formFunction', 'formArguments'];
        $end = ['formComment', 'formCost', 'formRows', 'formVolatility', 'formNullInput', 'formSecurity'];
        $buttons = ['create', 'cancel'];

        yield 'SQL/PL function' => [
            [],
            [
                'Name',
                'Arguments',
                'Returns',
                'Programming language',
                'Definition',
                'Comment',
                'Execution Cost',
                'Result Rows',
                'Properties',
            ],
            ['Name', 'Returns', 'Programming language', 'Definition'],
            [...$start, 'formReturns', 'formLanguage', 'formDefinition', ...$end, ...$buttons],
        ];
        yield 'internal function' => [
            ['language' => 'internal'],
            [
                'Name',
                'Arguments',
                'Returns',
                'Programming language',
                'Link Symbol',
                'Comment',
                'Execution Cost',
                'Result Rows',
                'Properties',
            ],
            ['Name', 'Returns', 'Programming language'],
            [...$start, 'formReturns', 'formLinkSymbol', ...$end, 'formWindow', ...$buttons],
        ];
        yield 'C function' => [
            ['language' => 'C'],
            [
                'Name',
                'Arguments',
                'Returns',
                'Programming language',
                'Object File',
                'Link Symbol',
                'Comment',
                'Execution Cost',
                'Result Rows',
                'Properties',
            ],
            ['Name', 'Returns', 'Programming language', 'Object File'],
            [...$start, 'formReturns', 'formObjectFile', 'formLinkSymbol', ...$end, 'formWindow', ...$buttons],
        ];
        $procedure = [
            ['Name', 'Arguments', 'Programming language', 'Definition', 'Comment', 'Properties'],
            ['Name', 'Programming language', 'Definition'],
            [...$start, 'formLanguage', 'formDefinition', 'formComment', 'formSecurity', ...$buttons],
        ];

        yield 'procedure' => [['kind' => 'procedure'], ...$procedure];
        // The language of a procedure is always chosen.
        yield 'procedure in C' => [['kind' => 'procedure', 'language' => 'C'], ...$procedure];
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function missingFields(): iterable
    {
        yield 'the name of a function' => [[], 'formFunction', 'You must give a name for your function.'];
        yield 'the definition of a function' => [[], 'formDefinition', 'You must give a definition for your function.'];
        yield 'the name of a procedure' => [
            ['kind' => 'procedure'],
            'formFunction',
            'You must give a name for your procedure.',
        ];
        yield 'the definition of a procedure' => [
            ['kind' => 'procedure'],
            'formDefinition',
            'You must give a definition for your procedure.',
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'action' => 'create',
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
        RunningServer::logIn();
        self::dropSchema();

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * @return list<string>
     */
    private static function attributes(\DOMElement $context, string $expression, string $name): array
    {
        return array_map(
            static fn (\DOMElement $element): string => $element->getAttribute($name),
            PageBody::query($context, $expression),
        );
    }

    private static function connection(): PhpPgAdminConnection
    {
        return RunningServer::connection(self::DATABASE);
    }

    private static function dropSchema(): void
    {
        self::connection()->exec(
            'SET client_min_messages TO warning; DROP SCHEMA IF EXISTS ' . self::quotedSchema() . ' CASCADE',
        );
    }

    /**
     * Valid values for all the fields of the forms, which differ from the defaults.
     *
     * @return array<string, string>
     */
    private static function fieldsInTheUrl(): array
    {
        return [
            'formArguments' => 'a integer',
            'formComment' => 'From the URL',
            'formCost' => '7',
            'formDefinition' => 'SELECT 7',
            'formFunction' => 'from_the_url',
            'formLanguage' => 'plpgsql',
            'formLinkSymbol' => 'int4pl',
            'formNullInput' => 'RETURNS NULL ON NULL INPUT',
            'formObjectFile' => '$libdir/plpgsql',
            'formReturns' => 'bigint',
            'formRows' => '7',
            'formSecurity' => 'SECURITY DEFINER',
            'formVolatility' => 'STABLE',
            'formWindow' => 'on',
        ];
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(PageBody::of(CreateFunction::class), 'form');
    }

    /**
     * 'f' for a function, 'p' for a procedure and 'w' for a window function.
     */
    private static function kind(Routine $routine): mixed
    {
        $statement = self::connection()->prepare('SELECT prokind FROM pg_catalog.pg_proc WHERE oid = :oid');
        $statement->execute(['oid' => $routine->Oid]);

        return $statement->fetchColumn();
    }

    /**
     * @return list<string>
     */
    private static function labelTargets(\DOMElement $form): array
    {
        return array_map(
            static fn (\DOMElement $label): string => $label->getAttribute('for'),
            PageBody::query($form, './table/tbody/tr/th[. = "Properties"]/label'),
        );
    }

    /**
     * The fields of a function in SQL that PostgreSQL creates.
     */
    private static function postAFunction(): void
    {
        $_POST = [
            'create' => 'Create',
            'formArguments' => 'a integer, b integer DEFAULT 2',
            'formDefinition' => 'SELECT a + b',
            'formFunction' => 'add_numbers',
            'formLanguage' => 'sql',
            'formReturns' => 'integer',
        ];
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
     * The quotes show that the name of the schema is quoted in the SQL.
     */
    private static function schema(): string
    {
        return TestEnvironment::perThread('ppa_test_"create_function"');
    }

    /**
     * The fields with what they show, without the choices of a select that are not selected, as the tests of other
     * threads change the types meanwhile.
     *
     * @return list<string>
     */
    private static function shownValues(\DOMElement $form): array
    {
        return array_map(
            static fn (\DOMElement $field): string => (string)$field->ownerDocument?->saveHTML($field),
            PageBody::query($form, './/input | .//textarea | .//option[@selected]'),
        );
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
     * @return list<string>
     */
    private static function texts(\DOMElement $context, string $expression): array
    {
        return array_map(
            static fn (\DOMElement $element): string => $element->textContent,
            PageBody::query($context, $expression),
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

    /**
     * @return list<string>
     */
    private static function values(\DOMElement $context, string $expression): array
    {
        return self::attributes($context, $expression, 'value');
    }
}
