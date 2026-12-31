<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\{Role, Routine};
use PhpPgAdmin\DDD\ValueObjects\Routine\Volatility;
use PhpPgAdmin\Session;
use PhpPgAdmin\Website\{AlterFunction, CreateFunction};
use PHPUnit\Framework\Attributes\{CoversClass, CoversMethod, DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, PageRedirect, RunningServer, TestEnvironment};

/**
 * The page connects on its own, so it would not see a routine in an open transaction of the test.
 */
#[CoversClass(AlterFunction::class)]
#[CoversMethod(CreateFunction::class, 'buildCodeRows')]
#[CoversMethod(CreateFunction::class, 'buildCommentRow')]
#[CoversMethod(CreateFunction::class, 'buildForm')]
#[CoversMethod(CreateFunction::class, 'buildHeading')]
#[CoversMethod(CreateFunction::class, 'buildInputRow')]
#[CoversMethod(CreateFunction::class, 'buildNumberRow')]
#[CoversMethod(CreateFunction::class, 'buildPropertiesRow')]
#[CoversMethod(CreateFunction::class, 'buildTextRow')]
#[CoversMethod(CreateFunction::class, 'databaseAndSchema')]
#[CoversMethod(CreateFunction::class, 'number')]
final class AlterFunctionTest extends TestCase
{
    /**
     * A function in SQL with all that the form shows but the rows, which only a function that returns a set has.
     */
    private const ADD_NUMBERS = "CREATE FUNCTION %s.add_numbers(a integer, b integer DEFAULT 2) RETURNS integer
        LANGUAGE sql IMMUTABLE STRICT SECURITY DEFINER COST 50 AS 'SELECT a + b';
        COMMENT ON FUNCTION %1\$s.add_numbers(integer, integer) IS 'Adds <two> numbers'";
    private const COUNT_TO = "CREATE FUNCTION %s.count_to(maximum integer) RETURNS SETOF integer
        LANGUAGE sql ROWS 20 AS 'SELECT generate_series(1, maximum)'";
    private const DATABASE = 'postgres';
    private const DO_NOTHING = "CREATE PROCEDURE %s.do_nothing(a integer) LANGUAGE sql AS 'SELECT a';
        COMMENT ON PROCEDURE %1\$s.do_nothing(integer) IS 'Does <nothing>'";
    private const EMPTY_FUNCTION = "CREATE FUNCTION %s.nothing() RETURNS void LANGUAGE sql AS ''";
    private const EMPTY_PROCEDURE = "CREATE PROCEDURE %s.nothing() LANGUAGE sql AS ''";
    private const HANDLER = "CREATE FUNCTION %s.handler() RETURNS language_handler
        LANGUAGE c AS '\$libdir/plpgsql', 'plpgsql_call_handler'";
    private const PASSWORD = 'ppa_test_password';
    private const ROW_COUNT = "CREATE FUNCTION %s.row_count() RETURNS bigint
        LANGUAGE internal WINDOW AS 'window_row_number'";

    /**
     * Of the test, as connecting takes a while.
     */
    private PhpPgAdminConnection $connection;

    public function testThePageHasTheTopBarAndATrailToTheFunction(): void
    {
        $this->create(self::ADD_NUMBERS);

        $body = PageBody::of(AlterFunction::class);

        $titles = array_map(
            static fn (\DOMElement $link): string => $link->getAttribute('title'),
            PageBody::query($body, './/div[@class="trail"]//a[@title and not(@class="help")]'),
        );
        self::assertSame(['Server', 'Database', 'Schema', 'Function'], $titles);

        $sqlLink = PageBody::field($body, 'toplink_sql');
        parse_str((string)parse_url($sqlLink->getAttribute('href'), PHP_URL_QUERY), $parameters);
        self::assertSame(self::DATABASE, $parameters['database'] ?? null);
        self::assertSame(self::schema(), $parameters['schema'] ?? null);
    }

    #[TestWith([self::ADD_NUMBERS, 'pg.function.alter'])]
    #[TestWith([self::DO_NOTHING, 'pg.procedure.alter'])]
    public function testTheHeadingLinksToTheHelpOfAlteringTheRoutine(string $statement, string $help): void
    {
        $this->create($statement);

        $h2 = PageBody::onlyElement(PageBody::of(AlterFunction::class), 'h2');

        self::assertSame('Alter', $h2->firstChild?->textContent);
        self::assertSame(
            'help.php?' . http_build_query(['help' => $help, 'server' => RunningServer::id()]),
            PageBody::onlyElement($h2, 'a')->getAttribute('href'),
        );
    }

    /**
     * @param list<string> $headings
     * @param list<string> $requiredHeadings
     * @param list<string> $names
     */
    #[DataProvider('fields')]
    public function testTheFormHasTheFieldsOfTheRoutine(
        string $statement,
        array $headings,
        array $requiredHeadings,
        array $names,
    ): void {
        $this->create($statement);

        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertFalse($form->hasAttribute('action'), 'The form posts to the URL of the page.');
        self::assertSame($headings, self::texts($form, './table/tbody/tr/th'));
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
            [...$names, 'formVersion'],
            array_map(
                static fn (\DOMElement $field): string => $field->getAttribute('name'),
                PageBody::query($form, './/*[@name]'),
            ),
        );
    }

    public function testTheFormShowsTheValuesOfTheFunction(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);

        $form = self::form();

        self::assertSame(
            ['add_numbers', 'SELECT a + b', 'Adds <two> numbers', '50'],
            array_map(
                static fn (string $id): string => PageBody::fieldValue($form, $id),
                ['formFunction', 'formDefinition', 'formComment', 'formCost'],
            ),
        );
        $textCells = './table/tbody/tr[th = "Arguments" or th = "Returns" or th = "Programming language"]/td';

        self::assertSame(['a integer, b integer DEFAULT 2', 'integer', 'sql'], self::texts($form, $textCells));

        foreach (
            [
                'formNullInput' => 'RETURNS NULL ON NULL INPUT',
                'formOwner' => rawurlencode($routine->Owner),
                'formSchema' => rawurlencode(self::schema()),
                'formSecurity' => 'SECURITY DEFINER',
                'formVolatility' => 'IMMUTABLE',
            ] as $id => $value
        ) {
            self::assertSame([$value], PageBody::selectedValues($form, $id), $id);
        }
    }

    public function testTheFormShowsTheRowsOfAFunctionThatReturnsASet(): void
    {
        $this->create(self::COUNT_TO);

        self::assertSame('20', PageBody::fieldValue(self::form(), 'formRows'));
    }

    /**
     * @param list<string> $values
     */
    #[TestWith([self::HANDLER, ['$libdir/plpgsql', 'plpgsql_call_handler']])]
    #[TestWith([self::ROW_COUNT, ['window_row_number']])]
    public function testTheFormShowsTheCodeOfACOrInternalFunction(string $statement, array $values): void
    {
        $this->create($statement);

        self::assertSame(
            $values,
            self::values(self::form(), './/input[@name="formObjectFile" or @name="formLinkSymbol"]'),
        );
    }

    public function testTheFormOffersTheSchemasOfTheDatabaseAndTheRolesOfTheServer(): void
    {
        $this->create(self::ADD_NUMBERS);
        $db = $this->connection;

        $form = self::form();

        self::assertSame(
            array_map(rawurlencode(...), $db->getSchemaNames()),
            self::values($form, './/select[@id="formSchema"]/option'),
        );
        self::assertSame(
            array_map(static fn (Role $role): string => rawurlencode($role->Name), $db->getRoles()),
            self::values($form, './/select[@id="formOwner"]/option'),
        );

        foreach (['formSchema', 'formOwner'] as $id) {
            self::assertFalse(PageBody::field($form, $id)->hasAttribute('multiple'), $id);
        }
    }

    public function testTheFormOffersARoleWithAnExpiryDateThatPhpCannotParse(): void
    {
        $this->create(self::ADD_NUMBERS);
        $this->connection->exec('CREATE ROLE ' . self::quote(self::owner()) . " VALID UNTIL '2031-12-31 04:05'");

        // PHP takes 31/12/2031 for a day in the 31st month.
        $form = RunningServer::withDateStyle('sql,dmy', self::form(...));

        self::assertContains(self::owner(), self::values($form, './/select[@id="formOwner"]/option'));
    }

    public function testTheFormOffersTheSchemaOfARoutineOfTheSystem(): void
    {
        // The schemas leave out those of the system, unless show_system is set.
        $_GET['schema'] = 'pg_catalog';
        $_GET['function_oid'] = (string)$this->oid("SELECT 'pg_catalog.int4pl(integer, integer)'::regprocedure");

        $form = self::form();

        self::assertSame(
            ['pg_catalog', ...array_map(rawurlencode(...), $this->connection->getSchemaNames())],
            self::values($form, './/select[@id="formSchema"]/option'),
        );
        self::assertSame(['pg_catalog'], PageBody::selectedValues($form, 'formSchema'));
    }

    /**
     * A select without the owner would select the first role, which the next post would give the function to.
     */
    public function testAnAlterKeepsAnOwnerWhoNoLongerExists(): void
    {
        $function = $this->create(self::ADD_NUMBERS);
        $this->connection->exec(sprintf(
            'CREATE ROLE %2$s; ALTER FUNCTION %1$s.add_numbers(integer, integer) OWNER TO %2$s',
            self::quote(self::schema()),
            self::quote(self::owner()),
        ));
        // PostgreSQL refuses to drop a role that owns something.
        $this->connection->prepare('DELETE FROM pg_catalog.pg_authid WHERE rolname = :owner')
            ->execute(['owner' => self::owner()]);
        $routine = $this->reread($function);

        $form = self::form();

        self::assertMatchesRegularExpression('/^unknown \(OID=\d+\)$/', $routine->Owner);
        self::assertSame([rawurlencode($routine->Owner)], PageBody::selectedValues($form, 'formOwner'));
        self::assertContains('pg_monitor', self::values($form, './/select[@id="formOwner"]/option'));

        $_POST = self::posted(['formComment' => 'Altered', 'formOwner' => rawurlencode($routine->Owner)]);

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));
        $altered = $this->reread($routine);

        self::assertSame(['Altered', $routine->Owner], [$altered->Comment, $altered->Owner]);
    }

    public function testTheButtonsAlterOrCancel(): void
    {
        $this->create(self::ADD_NUMBERS);

        $buttons = PageBody::onlyElement(self::form(), 'p');

        self::assertSame(
            '<p><input type="submit" name="alter" value="Alter">&nbsp;'
                . '<input type="submit" name="cancel" value="Cancel" formnovalidate="formnovalidate"></p>',
            $buttons->ownerDocument?->saveHTML($buttons),
        );
    }

    /**
     * Otherwise, a link could fill the form with code that looks like the code of the function.
     */
    #[TestWith([self::ADD_NUMBERS])]
    #[TestWith([self::COUNT_TO])]
    #[TestWith([self::HANDLER])]
    #[TestWith([self::DO_NOTHING])]
    public function testTheFormShowsNoValuesOfTheUrl(string $statement): void
    {
        $this->create($statement);
        $form = self::form();
        $_GET += [...self::fieldsInTheUrl(), 'formVersion' => 'another version'];

        $formOfTheLink = self::form();

        self::assertSame(self::shownValues($form), self::shownValues($formOfTheLink));
    }

    #[TestWith([''])]
    #[TestWith(['add_numbers'])]
    #[TestWith(['0'])]
    public function testWithoutTheRoutineThePageSaysSoAndAltersNothing(string $functionOid): void
    {
        $_GET['function_oid'] = $functionOid;
        $_POST = ['formFunction' => 'sum_numbers'];

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));

        $body = PageBody::of(AlterFunction::class);

        self::assertSame(['No functions found.'], self::texts($body, './p[not(@class)]'));
        self::assertSame([], PageBody::query($body, './/form'));
    }

    public function testCancelLeadsToTheListWithoutAlteringTheRoutine(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $_POST = ['cancel' => 'Cancel', 'formFunction' => 'sum_numbers'];

        self::assertSame(
            [
                'functions.php',
                [
                    'database' => self::DATABASE,
                    'schema' => self::schema(),
                    'server' => RunningServer::id(),
                    'subject' => 'schema',
                ],
            ],
            PageRedirect::afterPost(AlterFunction::class),
        );
        self::assertSame('add_numbers', $this->reread($routine)->Signature->Name);
    }

    public function testACancelInTheUrlDoesNotCancelAnAlter(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $_GET['cancel'] = 'Cancel';
        $_POST = self::posted(['formComment' => 'Altered']);

        $redirect = PageRedirect::afterPost(AlterFunction::class);

        self::assertSame('Function updated.', $redirect[1]['message'] ?? null);
        self::assertSame('Altered', $this->reread($routine)->Comment);
    }

    #[TestWith([self::ADD_NUMBERS, 'add_numbers (integer, integer)', 'Function updated.'])]
    #[TestWith([self::DO_NOTHING, 'do_nothing (integer)', 'Procedure updated.'])]
    public function testAnAlterLeadsToThePropertiesWithAMessage(
        string $statement,
        string $function,
        string $message,
    ): void {
        $routine = $this->create($statement);
        $_POST = self::posted(['formComment' => 'Altered']);

        self::assertSame(
            [
                'functions.php',
                [
                    'action' => 'properties',
                    'database' => self::DATABASE,
                    'function' => $function,
                    'function_oid' => (string)$routine->Oid,
                    'message' => $message,
                    'schema' => self::schema(),
                    'server' => RunningServer::id(),
                    'subject' => 'function',
                ],
            ],
            PageRedirect::afterPost(AlterFunction::class),
        );
        self::assertSame('Altered', $this->reread($routine)->Comment);
    }

    public function testAnAlterHandsTheFieldsOnToPostgreSql(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $this->connection->exec('CREATE ROLE ' . self::quote(self::owner()));
        $_POST = self::posted([
            'formComment' => 'Adds numbers',
            'formCost' => '2.5',
            'formDefinition' => 'SELECT b + a',
            'formFunction' => 'sum_numbers',
            'formNullInput' => 'CALLED ON NULL INPUT',
            'formOwner' => rawurlencode(self::owner()),
            'formSchema' => rawurlencode(self::otherSchema()),
            'formSecurity' => 'SECURITY INVOKER',
            'formVolatility' => 'STABLE',
        ]);

        $redirect = PageRedirect::afterPost(AlterFunction::class);
        $altered = $this->reread($routine);

        self::assertSame(
            [self::otherSchema(), 'sum_numbers'],
            [$altered->Signature->Schema, $altered->Signature->Name],
        );
        self::assertSame(['sum_numbers (integer, integer)', self::otherSchema()], [
            $redirect[1]['function'] ?? null,
            $redirect[1]['schema'] ?? null,
        ]);
        self::assertSame(self::owner(), $altered->Owner);
        self::assertSame('SELECT b + a', $altered->Implementation->Source);
        self::assertSame('Adds numbers', $altered->Comment);
        self::assertSame(Volatility::Stable, $altered->Attributes->Volatility);
        self::assertFalse($altered->Attributes->IsStrict);
        self::assertFalse($altered->Attributes->IsSecurityDefiner);
        self::assertSame(2.5, $altered->Attributes->ExecutionCost);
        // The arguments and the returned type stay, with the default value.
        self::assertSame(['a integer, b integer DEFAULT 2', 'integer'], [
            $altered->Signature->Arguments,
            $altered->Returns,
        ]);
    }

    public function testAnAlterStoresTheLineBreaksOfTheTextareasAsLineFeeds(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        // Browsers post every line break of a textarea as CRLF.
        $_POST = self::posted([
            'formComment' => "Adds\r\ntwo numbers",
            'formDefinition' => "SELECT a\r\n  + b",
        ]);

        PageRedirect::afterPost(AlterFunction::class);
        $altered = $this->reread($routine);

        self::assertSame("SELECT a\n  + b", $altered->Implementation->Source);
        self::assertSame("Adds\ntwo numbers", $altered->Comment);
    }

    /**
     * The selects have their values encoded, as an attribute can lose control characters, and browsers post line breaks
     * as CRLF. The function would go to another schema or owner, if there are any with the remaining names.
     */
    public function testAnAlterTakesTheControlCharactersOfTheChosenSchemaAndOwner(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $schema = self::withControlCharacters(self::otherSchema());
        $owner = self::withControlCharacters(self::owner());
        $this->connection->exec('CREATE SCHEMA ' . self::quote($schema) . '; CREATE ROLE ' . self::quote($owner));

        $form = self::form();

        self::assertContains(rawurlencode($schema), self::values($form, './/select[@id="formSchema"]/option'));
        self::assertContains(rawurlencode($owner), self::values($form, './/select[@id="formOwner"]/option'));

        $_POST = self::posted(['formOwner' => rawurlencode($owner), 'formSchema' => rawurlencode($schema)]);
        $redirect = PageRedirect::afterPost(AlterFunction::class);
        $altered = $this->reread($routine);

        self::assertSame($schema, $redirect[1]['schema'] ?? null);
        self::assertSame([$schema, $owner], [$altered->Signature->Schema, $altered->Owner]);
    }

    /**
     * The name of a schema, a role or a function can have control characters, which the fields of the form do not keep.
     */
    public function testAnAlterKeepsTheControlCharactersThatTheFieldsLose(): void
    {
        $handler = $this->create(self::HANDLER);
        $schema = self::withControlCharacters(self::otherSchema());
        $owner = self::withControlCharacters(self::owner());
        $this->connection->exec(sprintf(
            'CREATE SCHEMA %2$s; CREATE ROLE %3$s;
            ALTER FUNCTION %1$s.handler() OWNER TO %3$s;
            ALTER FUNCTION %1$s.handler() RENAME TO %4$s;
            ALTER FUNCTION %1$s.%4$s() SET SCHEMA %2$s',
            self::quote(self::schema()),
            self::quote($schema),
            self::quote($owner),
            self::quote(self::withControlCharacters('handler')),
        ));
        // PostgreSQL looks for the code when it creates a function in C, and there is none with such names.
        $this->connection->prepare('UPDATE pg_catalog.pg_proc SET probin = :file, prosrc = :symbol WHERE oid = :oid')
            ->execute([
                'file' => self::withControlCharacters('$libdir/plpgsql'),
                'oid' => $handler->Oid,
                'symbol' => self::withControlCharacters('plpgsql_call_handler'),
            ]);
        $routine = $this->reread($handler);
        // What browsers post for the unedited fields. Only the selects have their values encoded.
        $_POST = self::posted([
            'formCost' => '5',
            'formFunction' => 'handler.',
            'formLinkSymbol' => 'plpgsql_call_handler.',
            'formObjectFile' => '$libdir/plpgsql.',
            'formOwner' => rawurlencode($owner),
            'formSchema' => rawurlencode($schema),
        ]);

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));
        $altered = $this->reread($routine);

        self::assertSame(5.0, $altered->Attributes->ExecutionCost);
        self::assertEquals($routine->Signature, $altered->Signature);
        self::assertSame($routine->Owner, $altered->Owner);
        self::assertEquals($routine->Implementation, $altered->Implementation);
        self::assertSame(self::withControlCharacters('handler'), $altered->Signature->Name);
        self::assertFalse(Session::consumeBrowserReloadRequest());
    }

    /**
     * Browsers post a tab as it is, so a name without it was edited.
     */
    #[TestWith(["add\x1Bnumbers", 'add numbers'])]
    #[TestWith(["add\x1Bnumbers", 'sum'])]
    #[TestWith(["add\tnumbers", 'addnumbers'])]
    public function testAnAlterTakesAnEditedNameInPlaceOfOneWithControlCharacters(string $name, string $entered): void
    {
        $routine = $this->create(str_replace('add_numbers', self::quote($name), self::ADD_NUMBERS));
        $_POST = self::posted(['formFunction' => $entered]);

        self::assertSame($name, $routine->Signature->Name);

        PageRedirect::afterPost(AlterFunction::class);

        self::assertSame($entered, $this->reread($routine)->Signature->Name);
    }

    /**
     * The form posts its unedited fields too, with the values from when it was opened.
     */
    #[DataProvider('changesOfOthers')]
    public function testAnAlterRefusesAFormThatWasOpenedBeforeTheRoutineChanged(
        string $statement,
        string $change,
        string $message,
    ): void {
        $routine = $this->create($statement);
        $form = self::form();
        $version = PageBody::hiddenFields($form);
        self::assertSame(['formVersion'], array_column($version, 0));
        $_POST = ['alter' => 'Alter', 'formCost' => '7', ...array_column($version, 1, 0)];
        $this->connection->exec(
            'CREATE ROLE ' . self::quote(self::owner()) . ';'
                . sprintf($change, self::quote(self::schema()), self::quote(self::owner())),
        );
        $changed = $this->reread($routine);
        self::assertNotEquals($routine, $changed);

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        $body = PageBody::afterPost(AlterFunction::class);

        self::assertEquals($changed, $this->reread($routine));
        self::assertSame(
            [
                $message . ' - It was changed after this form was opened.'
                    . ' Open the form again to see its current values.',
            ],
            PageBody::messages($body),
        );
        // With the new version, posting the form once more would undo the change.
        self::assertSame($version, PageBody::hiddenFields($body));
    }

    public function testAnAlterTakesAFormThatWasOpenedBeforeAChangeThatItKeeps(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $_POST = self::posted(['formCost' => '7']);
        $this->connection->exec(sprintf(
            'REVOKE EXECUTE ON FUNCTION %1$s.add_numbers(integer, integer) FROM PUBLIC;
            ALTER FUNCTION %1$s.add_numbers(integer, integer) PARALLEL SAFE',
            self::quote(self::schema()),
        ));

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));

        self::assertSame(7.0, $this->reread($routine)->Attributes->ExecutionCost);
    }

    /**
     * PHP drops all the fields of a form that is larger than post_max_size.
     */
    #[TestWith([self::ADD_NUMBERS, 'Function update failed.'])]
    #[TestWith([self::DO_NOTHING, 'Procedure update failed.'])]
    public function testAFormThatArrivesWithoutItsFieldsAltersNothingAndSaysSo(string $statement, string $message): void
    {
        $routine = $this->create($statement);
        $version = PageBody::hiddenFields(self::form());

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        $body = PageBody::afterPost(AlterFunction::class);

        self::assertSame(
            [
                $message . ' - The fields of the form did not arrive.'
                    . ' The form may be larger than PHP accepts (post_max_size).',
            ],
            PageBody::messages($body),
        );
        self::assertEquals($routine, $this->reread($routine));
        // The form shows the routine as it is, so it can be posted again.
        self::assertSame($version, PageBody::hiddenFields($body));
    }

    /**
     * The form posts to the URL of the page, which can have more parameters than those that tell the routine.
     */
    #[TestWith([self::ADD_NUMBERS])]
    #[TestWith([self::COUNT_TO])]
    #[TestWith([self::HANDLER])]
    #[TestWith([self::DO_NOTHING])]
    public function testAnAlterTakesNoValuesFromTheUrl(string $statement): void
    {
        $routine = $this->create($statement);
        $_POST = self::posted([]);
        $_GET += self::fieldsInTheUrl();

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));

        self::assertEquals($routine, $this->reread($routine));
    }

    /**
     * Like a form that was opened before the page had a version. Next to the current version, the entered values would
     * undo with the next post what somebody else changed.
     */
    #[TestWith([self::ADD_NUMBERS])]
    #[TestWith([self::COUNT_TO])]
    #[TestWith([self::HANDLER])]
    #[TestWith([self::DO_NOTHING])]
    public function testAFormThatArrivesWithoutItsVersionAltersNothingAndShowsTheRoutineAsItIs(string $statement): void
    {
        $routine = $this->create($statement);
        $form = self::form();
        // The same values as in a link, but posted.
        $_POST = ['alter' => 'Alter', ...self::fieldsInTheUrl()];

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        $formAfterwards = PageBody::onlyElement(PageBody::afterPost(AlterFunction::class), 'form');

        self::assertEquals($routine, $this->reread($routine));
        self::assertSame(self::shownValues($form), self::shownValues($formAfterwards));
    }

    public function testAFormThatArrivesWithoutItsFieldsAltersNothingWithTheVersionInTheUrl(): void
    {
        $routine = $this->create(self::COUNT_TO);
        $_GET += [...self::fieldsInTheUrl(), ...array_column(PageBody::hiddenFields(self::form()), 1, 0)];

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));

        self::assertEquals($routine, $this->reread($routine));
    }

    public function testAnAlterMakesAFunctionReturnNullForNullArguments(): void
    {
        $routine = $this->create(self::COUNT_TO);
        $_POST = self::posted(['formNullInput' => 'RETURNS NULL ON NULL INPUT']);

        self::assertFalse($routine->Attributes->IsStrict);

        PageRedirect::afterPost(AlterFunction::class);

        self::assertTrue($this->reread($routine)->Attributes->IsStrict);
    }

    public function testAnAlterOfAFunctionThatReturnsASetTakesTheRows(): void
    {
        $routine = $this->create(self::COUNT_TO);
        $_POST = self::posted(['formRows' => '5']);

        PageRedirect::afterPost(AlterFunction::class);

        self::assertSame(5.0, $this->reread($routine)->Attributes->ResultRows);
    }

    #[TestWith(['', ''])]
    #[TestWith(['NONSENSE', 'many'])]
    public function testAnAlterWithoutValidAttributesKeepsThoseOfTheFunction(string $choice, string $number): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $_POST = self::posted([
            'formCost' => $number,
            'formNullInput' => $choice,
            'formRows' => $number,
            'formSecurity' => $choice,
            'formVolatility' => $choice,
        ]);

        PageRedirect::afterPost(AlterFunction::class);

        self::assertEquals($routine->Attributes, $this->reread($routine)->Attributes);
    }

    public function testAnAlterOfAProcedureChangesNoAttributeButTheSecurity(): void
    {
        $routine = $this->create(self::DO_NOTHING);
        // A procedure has none of the other attributes, so the form has no fields for them.
        $_POST = self::posted([
            'formCost' => '5',
            'formNullInput' => 'RETURNS NULL ON NULL INPUT',
            'formRows' => '5',
            'formSecurity' => 'SECURITY DEFINER',
            'formVolatility' => 'IMMUTABLE',
        ]);

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));
        $attributes = $this->reread($routine)->Attributes;

        self::assertTrue($attributes->IsSecurityDefiner);
        self::assertSame(Volatility::Volatile, $attributes->Volatility);
        self::assertFalse($attributes->IsStrict);
        self::assertSame(
            [$routine->Attributes->ExecutionCost, $routine->Attributes->ResultRows],
            [$attributes->ExecutionCost, $attributes->ResultRows],
        );
    }

    public function testAnAlterOfAnInternalFunctionTakesTheLinkSymbolAndKeepsItAWindowFunction(): void
    {
        $routine = $this->create(self::ROW_COUNT);
        // The form of an internal function has no definition.
        $_POST = self::posted(['formDefinition' => 'SELECT 1', 'formLinkSymbol' => 'window_rank']);

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));
        $altered = $this->reread($routine);

        self::assertSame(['internal', 'window_rank'], [
            $altered->Implementation->Language,
            $altered->Implementation->Source,
        ]);
        self::assertSame('w', $this->kind($routine));
    }

    public function testAnAlterOfACFunctionTakesTheObjectFileAndTheLinkSymbol(): void
    {
        $routine = $this->create(self::HANDLER);
        $_POST = self::posted(['formLinkSymbol' => 'plpgsql_validator', 'formObjectFile' => 'plpgsql']);

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));
        $implementation = $this->reread($routine)->Implementation;

        self::assertSame(['c', 'plpgsql_validator', 'plpgsql'], [
            $implementation->Language,
            $implementation->Source,
            $implementation->ObjectFile,
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    #[TestWith([['formFunction' => 'sum_numbers'], true])]
    #[TestWith([['formSchema' => 'other'], true])]
    #[TestWith([['formComment' => 'Adds numbers'], false])]
    public function testAnAlterOfTheNameOrTheSchemaReloadsTheBrowserTree(array $fields, bool $reloads): void
    {
        $this->create(self::ADD_NUMBERS);
        // The name of the other schema differs for each thread of the tests.
        $_POST = self::posted(str_replace('other', rawurlencode(self::otherSchema()), $fields));

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));

        self::assertSame($reloads, Session::consumeBrowserReloadRequest());
    }

    #[DataProvider('missingFields')]
    public function testWithoutANameOrADefinitionThePageSaysSoAndAltersNothing(
        string $statement,
        string $field,
        string $message,
    ): void {
        $routine = $this->create($statement);
        $_POST = self::posted(['formComment' => 'Never set', $field => '']);

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        self::assertSame([$message], PageBody::messages(PageBody::afterPost(AlterFunction::class)));
        self::assertSame($routine->Comment, $this->reread($routine)->Comment);
    }

    #[TestWith([self::EMPTY_FUNCTION])]
    #[TestWith([self::EMPTY_PROCEDURE])]
    public function testAnAlterOfARoutineWithAnEmptyDefinitionLeavesItEmpty(string $statement): void
    {
        $routine = $this->create($statement);
        // The browser posts the field of the definition as the form shows it.
        $_POST = self::posted(['formComment' => 'Does nothing', 'formDefinition' => '']);

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));
        $altered = $this->reread($routine);

        self::assertSame('Does nothing', $altered->Comment);
        self::assertSame('', $altered->Implementation->Source);
    }

    /**
     * @param non-empty-string $message
     */
    #[TestWith([self::ADD_NUMBERS, 'Function update failed. - SQLSTATE[42703]'])]
    #[TestWith([self::DO_NOTHING, 'Procedure update failed. - SQLSTATE[42703]'])]
    public function testAfterAFailedAlterThePageShowsTheErrorOfPostgreSql(string $statement, string $message): void
    {
        $routine = $this->create($statement);
        $_POST = self::posted(['formDefinition' => 'SELECT missing_column', 'formFunction' => 'renamed']);

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        $messages = PageBody::messages(PageBody::afterPost(AlterFunction::class));

        self::assertCount(1, $messages);
        self::assertStringStartsWith($message, $messages[0]);
        self::assertSame($routine->Signature->Name, $this->reread($routine)->Signature->Name);
    }

    /**
     * @param non-empty-string $message
     */
    #[TestWith(['FUNCTION', 'RETURNS integer LEAKPROOF', 'Function update failed. - SQLSTATE[42501]'])]
    #[TestWith(['PROCEDURE', "SET log_min_messages = 'error'", 'Procedure update failed. - SQLSTATE[42501]'])]
    public function testAnAlterOfCodeThatNeedsASuperuserSaysSo(string $kind, string $clauses, string $message): void
    {
        $owner = self::quote(self::owner());
        $password = self::PASSWORD;
        $this->connection->exec(
            "CREATE ROLE {$owner} LOGIN PASSWORD '{$password}';
            GRANT USAGE, CREATE ON SCHEMA " . self::quote(self::schema()) . " TO {$owner}",
        );
        $routine = $this->create(
            "CREATE {$kind} %1\$s.one() {$clauses} LANGUAGE sql AS 'SELECT 1';
            ALTER {$kind} %1\$s.one() OWNER TO {$owner}",
        );
        RunningServer::logInAs(self::owner(), $password);
        $_POST = self::posted(['formDefinition' => 'SELECT 2']);

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        $body = PageBody::afterPost(AlterFunction::class);
        $messages = PageBody::query($body, './/p[@class="message"]');

        self::assertCount(1, $messages);
        self::assertStringStartsWith($message, $messages[0]->textContent);
        self::assertCount(1, PageBody::query($messages[0], './br'));
        self::assertSame(
            'Only superusers can change this code, as LEAKPROOF and some SET parameters are reserved for them.',
            $messages[0]->lastChild?->textContent,
        );
        self::assertSame('SELECT 2', PageBody::fieldValue(PageBody::onlyElement($body, 'form'), 'formDefinition'));
        self::assertEquals($routine, $this->reread($routine));
    }

    public function testAnAlterWithACostBeyondTheRangeOfPostgreSqlShowsAnErrorAndAltersNothing(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $_POST = self::posted(['formComment' => 'Adds', 'formCost' => '1e39']);

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        self::assertSame(
            ['Function update failed. - COST must be at most 3.4028235E+38.'],
            PageBody::messages(PageBody::afterPost(AlterFunction::class)),
        );
        self::assertEquals($routine, $this->reread($routine));
    }

    /**
     * Browsers show no value in a number field for Infinity, and post it empty.
     */
    public function testAnAlterOfTheCodeKeepsAnInfiniteCost(): void
    {
        $routine = $this->create(str_replace('COST 50', 'COST 1e39', self::ADD_NUMBERS));
        $_POST = self::posted(['formCost' => '', 'formDefinition' => 'SELECT b + a']);

        self::assertNotNull(PageRedirect::afterPost(AlterFunction::class));
        $altered = $this->reread($routine);

        self::assertSame('SELECT b + a', $altered->Implementation->Source);
        self::assertSame(INF, $altered->Attributes->ExecutionCost);
    }

    public function testAfterAFailedAlterTheFormShowsTheEnteredValues(): void
    {
        $this->create(self::COUNT_TO);
        $_POST = self::posted([
            'formComment' => 'Counts <up>',
            'formCost' => '2.5',
            'formDefinition' => 'SELECT missing_column',
            'formFunction' => 'count_up',
            'formNullInput' => 'RETURNS NULL ON NULL INPUT',
            'formRows' => '5',
            'formSchema' => rawurlencode(self::otherSchema()),
            'formSecurity' => 'SECURITY DEFINER',
            'formVolatility' => 'IMMUTABLE',
        ]);

        $form = PageBody::onlyElement(PageBody::afterPost(AlterFunction::class), 'form');

        foreach (['formFunction', 'formDefinition', 'formComment', 'formCost', 'formRows'] as $id) {
            self::assertSame($_POST[$id], PageBody::fieldValue($form, $id), $id);
        }

        foreach (['formNullInput', 'formSchema', 'formSecurity', 'formVolatility'] as $id) {
            self::assertSame([$_POST[$id]], PageBody::selectedValues($form, $id), $id);
        }
    }

    /**
     * A select without the schema or the owner would select the first one, which the next post would take.
     */
    public function testAfterAFailedAlterTheFormStillSelectsNamesWithControlCharacters(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $schema = self::withControlCharacters(self::otherSchema());
        $owner = self::withControlCharacters(self::owner());
        $this->connection->exec(sprintf(
            'CREATE SCHEMA %2$s; CREATE ROLE %3$s;
            ALTER FUNCTION %1$s.add_numbers(integer, integer) OWNER TO %3$s;
            ALTER FUNCTION %1$s.add_numbers(integer, integer) SET SCHEMA %2$s',
            self::quote(self::schema()),
            self::quote($schema),
            self::quote($owner),
        ));
        $_POST = self::posted([
            'formDefinition' => 'SELECT missing_column',
            'formOwner' => rawurlencode($owner),
            'formSchema' => rawurlencode($schema),
        ]);

        $form = PageBody::onlyElement(PageBody::afterPost(AlterFunction::class), 'form');

        self::assertSame($schema, $this->reread($routine)->Signature->Schema);
        self::assertSame([rawurlencode($schema)], PageBody::selectedValues($form, 'formSchema'));
        self::assertSame([rawurlencode($owner)], PageBody::selectedValues($form, 'formOwner'));
    }

    /**
     * Another user can drop a role or a schema while the form offers it.
     */
    #[TestWith(['formOwner'])]
    #[TestWith(['formSchema'])]
    public function testAfterAFailedAlterTheFormStillSelectsAChoiceThatIsGone(string $field): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $_POST = self::posted([$field => 'gone']);

        $form = PageBody::onlyElement(PageBody::afterPost(AlterFunction::class), 'form');

        self::assertSame(['gone'], PageBody::selectedValues($form, $field));
        // The one of the function stays among the choices.
        self::assertContains(
            rawurlencode($field === 'formOwner' ? $routine->Owner : $routine->Signature->Schema),
            self::values($form, ".//select[@id=\"{$field}\"]/option"),
        );
    }

    public function testWithoutALoginThePageSaysThereIsNoRoutineAndAltersNothing(): void
    {
        $routine = $this->create(self::ADD_NUMBERS);
        $_POST = self::posted(['formFunction' => 'sum_numbers']);
        $_SESSION = [];

        self::assertNull(PageRedirect::afterPost(AlterFunction::class));
        self::assertSame(['No functions found.'], self::texts(PageBody::of(AlterFunction::class), './p[not(@class)]'));

        self::assertSame('add_numbers', $this->reread($routine)->Signature->Name);
    }

    #[TestWith(['database'])]
    #[TestWith(['schema'])]
    public function testWithoutADatabaseOrASchemaThePageFails(string $parameter): void
    {
        $this->create(self::ADD_NUMBERS);
        $_GET[$parameter] = '';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Missing required parameter: {$parameter}");
        $this->expectExceptionCode(400);

        PageBody::of(AlterFunction::class);
    }

    #[TestWith(['database'])]
    #[TestWith(['schema'])]
    public function testWithoutADatabaseOrASchemaThePageAltersNothing(string $parameter): void
    {
        $this->create(self::ADD_NUMBERS);
        $_POST = ['alter' => 'Alter', 'formFunction' => 'sum_numbers'];
        unset($_GET[$parameter]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Missing required parameter: {$parameter}");

        PageRedirect::afterPost(AlterFunction::class);
    }

    /**
     * The SQL has %1$s for the schema of the routine and %2$s for the role that becomes its owner.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function changesOfOthers(): iterable
    {
        $function = '%1$s.add_numbers(integer, integer)';
        $changes = [
            'code' => 'CREATE OR REPLACE FUNCTION %1$s.add_numbers(a integer, b integer DEFAULT 2) RETURNS integer
                LANGUAGE sql IMMUTABLE STRICT SECURITY DEFINER COST 50 AS \'SELECT b + a\'',
            'comment' => "COMMENT ON FUNCTION {$function} IS 'Adds numbers'",
            'cost' => "ALTER FUNCTION {$function} COST 60",
            'name' => "ALTER FUNCTION {$function} RENAME TO sum_numbers",
            'owner' => "ALTER FUNCTION {$function} OWNER TO %2\$s",
            'volatility' => "ALTER FUNCTION {$function} STABLE",
        ];

        foreach ($changes as $name => $change) {
            yield $name => [self::ADD_NUMBERS, $change, 'Function update failed.'];
        }

        yield 'owner of a procedure' => [
            self::DO_NOTHING,
            'ALTER PROCEDURE %1$s.do_nothing(integer) OWNER TO %2$s',
            'Procedure update failed.',
        ];
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>, list<string>}>
     */
    public static function fields(): iterable
    {
        $start = ['Schema', 'Name', 'Arguments'];
        $end = ['Comment', 'Execution Cost', 'Properties', 'Owner'];
        $required = ['Schema', 'Name', 'Returns', 'Programming language', 'Owner'];
        $attributes = ['formComment', 'formCost', 'formVolatility', 'formNullInput', 'formSecurity', 'formOwner'];
        $buttons = ['alter', 'cancel'];

        yield 'function in SQL' => [
            self::ADD_NUMBERS,
            [...$start, 'Returns', 'Programming language', 'Definition', ...$end],
            [...$required, 'Definition'],
            ['formSchema', 'formFunction', 'formDefinition', ...$attributes, ...$buttons],
        ];
        yield 'function that returns a set' => [
            self::COUNT_TO,
            [
                ...$start,
                'Returns',
                'Programming language',
                'Definition',
                'Comment',
                'Execution Cost',
                'Result Rows',
                'Properties',
                'Owner',
            ],
            [...$required, 'Definition'],
            [
                'formSchema',
                'formFunction',
                'formDefinition',
                'formComment',
                'formCost',
                'formRows',
                'formVolatility',
                'formNullInput',
                'formSecurity',
                'formOwner',
                ...$buttons,
            ],
        ];
        // PostgreSQL cannot change whether a function is a window function, so the form has no checkbox for it.
        yield 'internal function' => [
            self::ROW_COUNT,
            [...$start, 'Returns', 'Programming language', 'Link Symbol', ...$end],
            $required,
            ['formSchema', 'formFunction', 'formLinkSymbol', ...$attributes, ...$buttons],
        ];
        yield 'C function' => [
            self::HANDLER,
            [...$start, 'Returns', 'Programming language', 'Object File', 'Link Symbol', ...$end],
            [...$required, 'Object File'],
            ['formSchema', 'formFunction', 'formObjectFile', 'formLinkSymbol', ...$attributes, ...$buttons],
        ];
        yield 'procedure' => [
            self::DO_NOTHING,
            [...$start, 'Programming language', 'Definition', 'Comment', 'Properties', 'Owner'],
            ['Schema', 'Name', 'Programming language', 'Definition', 'Owner'],
            ['formSchema', 'formFunction', 'formDefinition', 'formComment', 'formSecurity', 'formOwner', ...$buttons],
        ];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function missingFields(): iterable
    {
        yield 'the name of a function' => [
            self::ADD_NUMBERS,
            'formFunction',
            'You must give a name for your function.',
        ];
        yield 'the definition of a function' => [
            self::ADD_NUMBERS,
            'formDefinition',
            'You must give a definition for your function.',
        ];
        yield 'the name of a procedure' => [
            self::DO_NOTHING,
            'formFunction',
            'You must give a name for your procedure.',
        ];
        yield 'the definition of a procedure' => [
            self::DO_NOTHING,
            'formDefinition',
            'You must give a definition for your procedure.',
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'action' => 'edit',
            'database' => self::DATABASE,
            'schema' => self::schema(),
            'server' => RunningServer::id(),
        ];
        $_POST = [];
        RunningServer::logIn();
        $this->connection = RunningServer::connection(self::DATABASE);
        $this->dropSchemasAndOwner();
        // The schema that a routine moves to.
        $this->connection->exec(
            'CREATE SCHEMA ' . self::quote(self::schema()) . '; CREATE SCHEMA ' . self::quote(self::otherSchema()),
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->dropSchemasAndOwner();

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * Creates the routine with the statement, which has %s for the schema, and lets the page alter it.
     */
    private function create(string $statement): Routine
    {
        $db = $this->connection;
        $db->exec(sprintf($statement, self::quote(self::schema())));
        $oid = $this->oid(
            'SELECT max(oid) FROM pg_catalog.pg_proc
            WHERE pronamespace = ' . $db->quote(self::schema()) . '::regnamespace',
        );

        $_GET['function_oid'] = (string)$oid;

        return $db->getRoutine($oid) ?? self::fail('The routine was not created.');
    }

    private function dropSchemasAndOwner(): void
    {
        $schemas = [self::schema(), self::otherSchema(), self::withControlCharacters(self::otherSchema())];
        $owners = [self::owner(), self::withControlCharacters(self::owner())];

        $this->connection->exec(
            'SET client_min_messages TO warning;
            DROP SCHEMA IF EXISTS ' . implode(', ', array_map(self::quote(...), $schemas)) . ' CASCADE;
            DROP ROLE IF EXISTS ' . implode(', ', array_map(self::quote(...), $owners)),
        );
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

    /**
     * @param string $query What selects the OID, like "SELECT max(oid) FROM pg_catalog.pg_proc".
     */
    private function oid(string $query): int
    {
        $statement = $this->connection->query("SELECT ({$query})::bigint");
        self::assertNotFalse($statement);
        $oid = $statement->fetchColumn();
        self::assertIsInt($oid);

        return $oid;
    }

    private function reread(Routine $routine): Routine
    {
        return $this->connection->getRoutine($routine->Oid) ?? self::fail('The routine no longer exists.');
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

    /**
     * Valid values for all the fields of the forms, which differ from those of the routines.
     *
     * @return array<string, string>
     */
    private static function fieldsInTheUrl(): array
    {
        return [
            'formComment' => 'From the URL',
            'formCost' => '7',
            'formDefinition' => 'SELECT 7',
            'formFunction' => 'from_the_url',
            'formLinkSymbol' => 'plpgsql_validator',
            'formNullInput' => 'RETURNS NULL ON NULL INPUT',
            'formObjectFile' => 'plpgsql',
            'formOwner' => 'pg_monitor',
            'formRows' => '7',
            'formSchema' => rawurlencode(self::otherSchema()),
            'formSecurity' => 'SECURITY DEFINER',
            'formVolatility' => 'STABLE',
        ];
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(PageBody::of(AlterFunction::class), 'form');
    }

    /**
     * The percent sign shows that the page decodes the name only once.
     */
    private static function otherSchema(): string
    {
        return TestEnvironment::perThread('ppa_test_alter_function_100%25_moved');
    }

    private static function owner(): string
    {
        return TestEnvironment::perThread('ppa_test_alter_function_owner');
    }

    /**
     * What the form of the routine posts for the entered fields and its version, without the unedited fields.
     *
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private static function posted(array $fields): array
    {
        return ['alter' => 'Alter', ...$fields, ...array_column(PageBody::hiddenFields(self::form()), 1, 0)];
    }

    private static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * The quotes show that the name of the schema is quoted in the SQL.
     */
    private static function schema(): string
    {
        return TestEnvironment::perThread('ppa_test_"alter_function"');
    }

    /**
     * The fields with what they show, without the choices of a select that are not selected, as the tests of other
     * threads change the schemas and the roles meanwhile.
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
    private static function texts(\DOMElement $context, string $expression): array
    {
        return array_map(
            static fn (\DOMElement $element): string => $element->textContent,
            PageBody::query($context, $expression),
        );
    }

    /**
     * @return list<string>
     */
    private static function values(\DOMElement $context, string $expression): array
    {
        return self::attributes($context, $expression, 'value');
    }

    /**
     * The name with the first and the last control characters around the tab, and a line break, before a dot.
     */
    private static function withControlCharacters(string $name): string
    {
        return $name . "\x01\x08\x1F\n.";
    }
}
