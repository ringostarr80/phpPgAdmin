<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature, Volatility};
use PhpPgAdmin\Website\Functions;
use PHPUnit\Framework\Attributes\{CoversMethod, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\PageBody;

#[CoversMethod(Functions::class, 'buildFunctionList')]
#[CoversMethod(Functions::class, 'buildFunctionRow')]
#[CoversMethod(Functions::class, 'buildFunctionsTable')]
#[CoversMethod(Functions::class, 'buildHtmlBody')]
#[CoversMethod(Functions::class, 'buildLinkCell')]
#[CoversMethod(Functions::class, 'buildMultipleActionsTable')]
final class FunctionsTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    private const DATABASE = 'ppa_test_database';

    private const SCHEMA = 'ppa_test_schema';

    public function testTheTableHasAColumnPerPropertyAndThreeForTheActions(): void
    {
        $table = self::functionsTable([self::routine(16_384, 'one')]);

        $headings = PageBody::query($table, './thead/tr/th');

        self::assertSame(
            ['', 'Function', 'Returns', 'Owner', 'Programming language', 'Actions', 'Comment'],
            array_map(static fn (\DOMElement $th): string => $th->textContent, $headings),
        );
        // The one above the checkboxes has no class, like in the legacy Misc::printTable().
        self::assertSame(
            ['', 'data', 'data', 'data', 'data', 'data', 'data'],
            array_map(static fn (\DOMElement $th): string => $th->getAttribute('class'), $headings),
        );
        // Alter, Drop and Privileges.
        self::assertSame(
            ['', '', '', '', '', '3', ''],
            array_map(static fn (\DOMElement $th): string => $th->getAttribute('colspan'), $headings),
        );
    }

    public function testOneRowPerFunction(): void
    {
        $table = self::functionsTable([
            self::routine(16_384, 'add_numbers', 'integer, integer', comment: 'Adds numbers'),
            self::routine(16_385, 'refresh', returns: '', language: 'plpgsql', owner: 'bob'),
        ]);

        // The first cell holds the checkbox.
        $actions = ['Alter', 'Drop', 'Privileges'];
        self::assertSame(
            [
                ['', 'add_numbers (integer, integer)', 'integer', 'alice', 'sql', ...$actions, 'Adds numbers'],
                // A procedure, which returns nothing.
                ['', 'refresh ()', '', 'bob', 'plpgsql', ...$actions, ''],
            ],
            self::cellTexts($table),
        );
    }

    public function testTheLinksOfARowLeadToTheFunctionAndItsActions(): void
    {
        $table = self::functionsTable([self::routine(16_384, 'add_numbers', 'integer, integer', schema: 'other')]);

        $functionParams = [
            'database' => self::DATABASE,
            'function' => 'add_numbers (integer, integer)',
            'function_oid' => '16384',
            'schema' => 'other',
            'server' => self::SERVER_ID,
        ];

        self::assertSame(
            [
                'redirect.php?' . http_build_query([
                    'action' => 'properties',
                    ...$functionParams,
                    'subject' => 'function',
                ]),
                'functions.php?' . http_build_query(['action' => 'edit', ...$functionParams]),
                'drop_function.php?' . http_build_query([
                    'database' => self::DATABASE,
                    'function_oid' => '16384',
                    'schema' => 'other',
                    'server' => self::SERVER_ID,
                ]),
                'privileges.php?' . http_build_query([...$functionParams, 'subject' => 'function']),
            ],
            array_map(
                static fn (\DOMElement $a): string => $a->getAttribute('href'),
                PageBody::query($table, './tbody/tr/td/a'),
            ),
        );
    }

    public function testTheRowsAndTheirActionsAlternate(): void
    {
        $table = self::functionsTable([
            self::routine(16_384, 'one'),
            self::routine(16_385, 'two'),
            self::routine(16_386, 'three'),
        ]);

        $classes = [];

        foreach (PageBody::query($table, './tbody/tr') as $tr) {
            $classes[] = [
                $tr->getAttribute('class'),
                array_map(
                    static fn (\DOMElement $td): string => $td->getAttribute('class'),
                    PageBody::query($tr, './td'),
                ),
            ];
        }

        // Like the tables of the legacy pages (Misc::printTable()). Some themes style the comments.
        $cells = static fn (int $row): array => [
            ...['', '', '', '', ''],
            ...array_fill(0, 3, "opbutton{$row}"),
            'comment_cell',
        ];
        self::assertSame([['data1', $cells(1)], ['data2', $cells(2)], ['data1', $cells(1)]], $classes);
    }

    public function testTheCheckboxesHoldTheOidsOfTheFunctions(): void
    {
        $table = self::functionsTable([self::routine(16_384, 'one'), self::routine(16_385, 'two')]);

        $checkboxes = PageBody::query($table, './tbody/tr/td[1]/input');

        self::assertSame(
            [['checkbox', 'function_oid[]', '16384'], ['checkbox', 'function_oid[]', '16385']],
            array_map(
                static fn (\DOMElement $input): array => [
                    $input->getAttribute('type'),
                    $input->getAttribute('name'),
                    $input->getAttribute('value'),
                ],
                $checkboxes,
            ),
        );
    }

    public function testTextsAreEscaped(): void
    {
        $dom = new \DOMDocument();
        $list = Functions::buildFunctionList(
            $dom,
            [self::routine(16_384, 'f<&>', comment: 'a <b> & c', owner: 'R&D')],
            self::SERVER_ID,
            self::DATABASE,
            self::SCHEMA,
        );

        $html = (string)$dom->saveHTML($list);
        self::assertStringContainsString('>f&lt;&amp;&gt; ()</a>', $html);
        self::assertStringContainsString('<td>R&amp;D</td>', $html);
        self::assertStringContainsString('<td class="comment_cell">a &lt;b&gt; &amp; c</td>', $html);
    }

    public function testTheFormPostsTheCheckedFunctionsToTheConfirmationOfTheDrop(): void
    {
        $form = self::functionList([self::routine(16_384, 'one')]);

        self::assertSame('form', $form->tagName);
        self::assertSame('multi_form', $form->getAttribute('id'));
        self::assertSame(
            'drop_function.php?' . http_build_query([
                'database' => self::DATABASE,
                'schema' => self::SCHEMA,
                'server' => self::SERVER_ID,
            ]),
            $form->getAttribute('action'),
        );
        self::assertSame('post', $form->getAttribute('method'));
        self::assertSame('multipart/form-data', $form->getAttribute('enctype'));
        self::assertSame(['table', 'br', 'table'], array_map(
            static fn (\DOMElement $child): string => $child->tagName,
            PageBody::query($form, './*'),
        ));
        self::assertSame([], PageBody::hiddenFields($form));
    }

    public function testTheActionsOnMultipleLinesOfferToDropTheCheckedFunctions(): void
    {
        $actionsTable = PageBody::query(self::functionList([self::routine(16_384, 'one')]), './table[2]')[0];

        $th = PageBody::onlyElement($actionsTable, 'th');
        self::assertSame('Actions on multiple lines', $th->textContent);
        self::assertSame(['data', 'text-align: left', '3'], [
            $th->getAttribute('class'),
            $th->getAttribute('style'),
            $th->getAttribute('colspan'),
        ]);

        $row = PageBody::query($actionsTable, './tbody/tr')[0];
        self::assertSame('row1', $row->getAttribute('class'));
        self::assertSame(
            ['Select all / Unselect all', "\u{a0}--->\u{a0}", '--Drop'],
            array_map(static fn (\DOMElement $td): string => $td->textContent, PageBody::query($row, './td')),
        );
        self::assertSame(
            [['#', 'javascript:checkAll(true);'], ['#', 'javascript:checkAll(false);']],
            array_map(
                static fn (\DOMElement $a): array => [$a->getAttribute('href'), $a->getAttribute('onclick')],
                PageBody::query($row, './td[1]/a'),
            ),
        );

        $select = PageBody::onlyElement($row, 'select');
        self::assertSame('action', $select->getAttribute('name'));
        self::assertSame(
            [['', '--'], ['confirm_drop', 'Drop']],
            array_map(
                static fn (\DOMElement $option): array => [$option->getAttribute('value'), $option->textContent],
                PageBody::query($select, './option'),
            ),
        );

        $submits = PageBody::query($row, './/input[@type="submit"]');
        self::assertCount(1, $submits);
        self::assertSame('Execute', $submits[0]->getAttribute('value'));
        self::assertFalse($submits[0]->hasAttribute('name'));
    }

    public function testWithoutFunctionsTheListSaysSo(): void
    {
        $element = self::functionList([]);

        self::assertSame('p', $element->tagName);
        self::assertSame('No functions found.', $element->textContent);
    }

    #[TestWith(['database'])]
    #[TestWith(['schema'])]
    public function testWithoutADatabaseOrASchemaThePageIsABadRequest(string $parameter): void
    {
        $_GET = ['database' => self::DATABASE, 'schema' => self::SCHEMA, 'server' => self::SERVER_ID];
        unset($_GET[$parameter]);
        $_POST = [];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage("Missing required parameter: {$parameter}");

        PageBody::of(Functions::class);
    }

    public function testWithoutALoginThePageFindsNoFunctions(): void
    {
        $_GET = ['database' => self::DATABASE, 'schema' => self::SCHEMA, 'server' => self::SERVER_ID];
        $_POST = [];

        // Without a login, there is no server to read the functions from, which the integration tests check.
        $body = PageBody::of(Functions::class);

        self::assertSame(
            ['No functions found.'],
            array_map(static fn (\DOMElement $p): string => $p->textContent, PageBody::query($body, './p')),
        );
        self::assertSame([], PageBody::query($body, './/form[@id="multi_form"]'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }

    /**
     * The texts of the cells of the rows of the functions.
     *
     * @return list<list<string>>
     */
    private static function cellTexts(\DOMElement $table): array
    {
        return array_map(
            static fn (\DOMElement $tr): array => array_map(
                static fn (\DOMElement $td): string => $td->textContent,
                PageBody::query($tr, './td'),
            ),
            PageBody::query($table, './tbody/tr'),
        );
    }

    /**
     * @param list<Routine> $routines
     */
    private static function functionList(array $routines): \DOMElement
    {
        return Functions::buildFunctionList(
            new \DOMDocument(),
            $routines,
            self::SERVER_ID,
            self::DATABASE,
            self::SCHEMA,
        );
    }

    /**
     * @param non-empty-list<Routine> $routines
     */
    private static function functionsTable(array $routines): \DOMElement
    {
        return PageBody::query(self::functionList($routines), './table[1]')[0];
    }

    private static function routine(
        int $oid,
        string $name,
        string $argumentTypes = '',
        string $comment = '',
        string $schema = 'public',
        string $returns = 'integer',
        string $language = 'sql',
        string $owner = 'alice',
    ): Routine {
        return new Routine(
            oid: $oid,
            signature: new Signature(schema: $schema, name: $name, argumentTypes: $argumentTypes),
            returns: $returns,
            owner: $owner,
            implementation: new Implementation(language: $language, source: 'SELECT 1'),
            attributes: new Attributes(
                volatility: Volatility::Volatile,
                isStrict: false,
                isSecurityDefiner: false,
                executionCost: 100,
                resultRows: 0,
            ),
            comment: $comment,
        );
    }
}
