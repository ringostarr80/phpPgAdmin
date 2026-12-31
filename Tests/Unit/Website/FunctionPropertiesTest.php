<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature, Volatility};
use PhpPgAdmin\Website\FunctionProperties;
use PHPUnit\Framework\Attributes\{CoversMethod, DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\PageBody;

#[CoversMethod(FunctionProperties::class, 'buildCodeRows')]
#[CoversMethod(FunctionProperties::class, 'buildDefinition')]
#[CoversMethod(FunctionProperties::class, 'buildFlags')]
#[CoversMethod(FunctionProperties::class, 'buildHtmlBody')]
#[CoversMethod(FunctionProperties::class, 'buildPropertiesTable')]
#[CoversMethod(FunctionProperties::class, 'buildRow')]
#[CoversMethod(FunctionProperties::class, 'routine')]
final class FunctionPropertiesTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    private const DATABASE = 'ppa_test_database';

    private const SCHEMA = 'ppa_test_schema';

    /**
     * The name of the function with the types of its arguments, as the links to the page pass it.
     */
    private const FUNCTION_SIGNATURE = 'add_numbers (integer, integer)';

    public function testTheTableShowsThePropertiesOfTheFunction(): void
    {
        $table = FunctionProperties::buildPropertiesTable(new \DOMDocument(), self::routine());

        self::assertSame('width: 90%', $table->getAttribute('style'));
        // Tag, class, columns spanned and text of each cell.
        self::assertSame(
            [
                [
                    ['th', 'data', '', 'Function'],
                    ['th', 'data', '', 'Arguments'],
                    ['th', 'data', '', 'Returns'],
                    ['th', 'data', '', 'Programming language'],
                ],
                [
                    ['td', 'data1', '', 'add_numbers'],
                    // As in CREATE FUNCTION, with the default values.
                    ['td', 'data1', '', 'a integer, b integer DEFAULT 2'],
                    ['td', 'data1', '', 'integer'],
                    ['td', 'data1', '', 'sql'],
                ],
                [['th', 'data', '4', 'Definition']],
                // The number of the only line, and the line.
                [['td', 'data1', '4', "1\nSELECT a + b"]],
                [['th', 'data required', '4', 'Function Costing']],
                [['td', 'data1', '2', 'Execution Cost: 50'], ['td', 'data1', '2', 'Result Rows: 0']],
                [['th', 'data', '4', 'Properties']],
                [['td', 'data1', '4', 'IMMUTABLERETURNS NULL ON NULL INPUTSECURITY DEFINER']],
                [['td', 'data1', '4', 'Owner: alice']],
            ],
            self::cells($table, './tr'),
        );
    }

    /**
     * @param list<list<array{string, string, string, string}>> $expectedRows
     */
    #[DataProvider('codeOrigins')]
    public function testTheRowsAfterTheFirstTwoShowWhereTheCodeComesFrom(
        Implementation $implementation,
        array $expectedRows,
    ): void {
        $table = FunctionProperties::buildPropertiesTable(new \DOMDocument(), self::routine($implementation));

        self::assertSame($expectedRows, self::cells($table, './tr[position() = 3 or position() = 4]'));
    }

    public function testTheDefinitionIsHighlightedBesideTheNumbersOfItsLines(): void
    {
        $code = "BEGIN\n  RETURN 1; -- one\nEND";
        $table = FunctionProperties::buildPropertiesTable(
            new \DOMDocument(),
            self::routine(new Implementation(language: 'plpgsql', source: $code)),
        );

        $cells = PageBody::query($table, './tr[4]/td/table/tr/td');
        self::assertSame(
            [
                ['data1', 'vertical-align: top; padding-right: 10px;'],
                ['data1', 'vertical-align: top;'],
            ],
            array_map(
                static fn (\DOMElement $td): array => [$td->getAttribute('class'), $td->getAttribute('style')],
                $cells,
            ),
        );

        [$numbers, $definition] = array_map(
            static fn (\DOMElement $td): \DOMElement => PageBody::onlyElement($td, 'pre'),
            $cells,
        );
        self::assertSame(['data1', 'data1'], [$numbers->getAttribute('class'), $definition->getAttribute('class')]);
        self::assertSame("1\n2\n3", $numbers->textContent);
        // With a line break first, which the HTML parser drops.
        self::assertSame("\n{$code}", $definition->textContent);
        self::assertSame(['BEGIN', 'RETURN', 'END'], self::texts($definition, './span[@class="keyword"]'));
        self::assertSame(['-- one'], self::texts($definition, './span[@class="comment"]'));
    }

    public function testADefinitionThatStartsWithALineBreakKeepsIt(): void
    {
        $code = "\nBEGIN\nEND\n";
        $table = FunctionProperties::buildPropertiesTable(
            new \DOMDocument(),
            self::routine(new Implementation(language: 'plpgsql', source: $code)),
        );

        [$numbers, $definition] = PageBody::query($table, './tr[4]/td/table/tr/td/pre');
        // The last number is the one of the line after the last line break, which is empty.
        self::assertSame("1\n2\n3\n4", $numbers->textContent);
        self::assertSame("\n{$code}", $definition->textContent);
    }

    public function testTheCostsAndTheFlagsAreThoseOfTheFunction(): void
    {
        $routine = self::routine(attributes: new Attributes(
            volatility: Volatility::Stable,
            isStrict: false,
            isSecurityDefiner: false,
            executionCost: 0.5,
            resultRows: 20,
        ));
        $table = FunctionProperties::buildPropertiesTable(new \DOMDocument(), $routine);

        self::assertSame(['Execution Cost: 0.5', 'Result Rows: 20'], self::texts($table, './tr[6]/td'));
        // One per line.
        self::assertSame(
            [
                ['#text', 'STABLE'],
                ['br', ''],
                ['#text', 'CALLED ON NULL INPUT'],
                ['br', ''],
                ['#text', 'SECURITY INVOKER'],
                ['br', ''],
            ],
            array_map(
                static fn (\DOMNode $node): array => [$node->nodeName, $node->textContent],
                iterator_to_array(PageBody::query($table, './tr[8]/td')[0]->childNodes),
            ),
        );
    }

    public function testTextsAreEscaped(): void
    {
        $dom = new \DOMDocument();
        $table = FunctionProperties::buildPropertiesTable(
            $dom,
            self::routine(
                implementation: new Implementation(language: 'internal', source: '<b>'),
                owner: 'R&D',
            ),
        );

        $html = (string)$dom->saveHTML($table);
        self::assertStringContainsString('<td class="data1" colspan="4">&lt;b&gt;</td>', $html);
        self::assertStringContainsString('<td class="data1" colspan="4">Owner: R&amp;D</td>', $html);
    }

    #[TestWith(['database'])]
    #[TestWith(['schema'])]
    public function testWithoutADatabaseOrASchemaThePageIsABadRequest(string $parameter): void
    {
        unset($_GET[$parameter]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage("Missing required parameter: {$parameter}");

        PageBody::of(FunctionProperties::class);
    }

    public function testThePageHasATrailToTheFunctionAndTheTabsOfTheFunction(): void
    {
        $body = PageBody::of(FunctionProperties::class);

        self::assertSame(
            ['Server', 'Database', 'Schema', 'Function'],
            array_map(
                static fn (\DOMElement $link): string => $link->getAttribute('title'),
                PageBody::query($body, './/div[@class="trail"]//a[@title and not(@class="help")]'),
            ),
        );
        self::assertSame(
            [self::FUNCTION_SIGNATURE],
            self::texts($body, './/div[@class="trail"]//a[@title="Function"]/span[@class="label"]'),
        );

        $tabLinks = PageBody::query($body, './table[@class="tabs"]//td/a');
        self::assertSame(['Definition', 'Privileges'], array_map(
            static fn (\DOMElement $a): string => $a->textContent,
            $tabLinks,
        ));
        self::assertSame(
            ['Definition'],
            self::texts($body, './table[@class="tabs"]//td[@class="tab active"]/a/span[@class="label"]'),
        );
        self::assertSame(
            'privileges.php?' . http_build_query([
                'database' => self::DATABASE,
                'function' => self::FUNCTION_SIGNATURE,
                'function_oid' => '16384',
                'schema' => self::SCHEMA,
                'server' => self::SERVER_ID,
                'subject' => 'function',
            ]),
            $tabLinks[1]->getAttribute('href'),
        );
    }

    /**
     * @param list<string> $expectedMessages
     */
    #[TestWith(['Function updated.', ['Function updated.']])]
    #[TestWith(['', []])]
    public function testThePageShowsTheMessageThatItIsGiven(string $message, array $expectedMessages): void
    {
        $_GET['message'] = $message;

        self::assertSame($expectedMessages, PageBody::messages(PageBody::of(FunctionProperties::class)));
    }

    public function testWithoutALoginThePageFindsNoFunction(): void
    {
        // Without a login, there is no server to read the function from, which the integration tests check.
        $body = PageBody::of(FunctionProperties::class);

        self::assertSame(['No functions found.'], self::texts($body, './p'));
        self::assertSame([], PageBody::query($body, './table[@style]'));
        self::assertSame([], PageBody::query($body, './ul[@class="navlink"]'));
    }

    /**
     * @return iterable<string, array{Implementation, list<list<array{string, string, string, string}>>}>
     */
    public static function codeOrigins(): iterable
    {
        yield 'c, from a library' => [
            new Implementation(language: 'c', source: 'plpgsql_call_handler', objectFile: '$libdir/plpgsql'),
            [
                [['th', 'data', '2', 'Object File'], ['th', 'data', '2', 'Link Symbol']],
                [['td', 'data1', '2', '$libdir/plpgsql'], ['td', 'data1', '2', 'plpgsql_call_handler']],
            ],
        ];
        yield 'internal, from PostgreSQL itself' => [
            new Implementation(language: 'internal', source: 'int4pl'),
            [
                [['th', 'data', '4', 'Link Symbol']],
                [['td', 'data1', '4', 'int4pl']],
            ],
        ];
        yield 'any other, from the definition' => [
            new Implementation(language: 'plv8', source: 'return 1;'),
            [
                [['th', 'data', '4', 'Definition']],
                [['td', 'data1', '4', "1\nreturn 1;"]],
            ],
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'database' => self::DATABASE,
            'function' => self::FUNCTION_SIGNATURE,
            'function_oid' => '16384',
            'schema' => self::SCHEMA,
            'server' => self::SERVER_ID,
        ];
        $_POST = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * The tag, the class, the columns spanned and the text of each cell of the rows.
     *
     * @return list<list<array{string, string, string, string}>>
     */
    private static function cells(\DOMElement $table, string $rows): array
    {
        return array_map(
            static fn (\DOMElement $tr): array => array_map(
                static fn (\DOMElement $cell): array => [
                    $cell->tagName,
                    $cell->getAttribute('class'),
                    $cell->getAttribute('colspan'),
                    $cell->textContent,
                ],
                PageBody::query($tr, './*'),
            ),
            PageBody::query($table, $rows),
        );
    }

    private static function routine(
        Implementation $implementation = new Implementation(language: 'sql', source: 'SELECT a + b'),
        Attributes $attributes = new Attributes(
            volatility: Volatility::Immutable,
            isStrict: true,
            isSecurityDefiner: true,
            executionCost: 50,
            resultRows: 0,
        ),
        string $owner = 'alice',
    ): Routine {
        return new Routine(
            oid: 16_384,
            signature: new Signature(
                schema: self::SCHEMA,
                name: 'add_numbers',
                argumentTypes: 'integer, integer',
                arguments: 'a integer, b integer DEFAULT 2',
                identityArguments: 'IN integer, IN integer',
            ),
            returns: 'integer',
            owner: $owner,
            implementation: $implementation,
            attributes: $attributes,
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
}
