<?php

declare(strict_types=1);

namespace Tests\Unit\WebsiteComponents;

use PhpPgAdmin\WebsiteComponents\SyntaxHighlighter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SyntaxHighlighter::class)]
final class SyntaxHighlighterTest extends TestCase
{
    /**
     * The definition of count_to() in e2e/support/functions.ts.
     */
    private const COUNT_TO = "BEGIN\n  -- counts\n  RETURN QUERY SELECT generate_series(1, maximum);\nEND";

    /**
     * @param list<array{?string, string}> $pieces
     */
    #[DataProvider('codes')]
    public function testPiecesHaveTheClassesOfTheirSyntax(string $language, string $code, array $pieces): void
    {
        $pre = SyntaxHighlighter::buildCode(new \DOMDocument(), $code, $language);

        self::assertSame('pre', $pre->tagName);
        self::assertSame($pieces, self::pieces($pre));
    }

    public function testTheCodeOfALanguageWithoutASyntaxIsShownAsItIs(): void
    {
        $code = "return 'x'; // y";

        $pre = SyntaxHighlighter::buildCode(new \DOMDocument(), $code, 'plv8');

        self::assertSame([[null, $code]], self::pieces($pre));
    }

    public function testTheCodeIsTextAndNoMarkup(): void
    {
        $dom = new \DOMDocument();

        $pre = SyntaxHighlighter::buildCode($dom, "SELECT '<b>' -- & </pre>", 'sql');

        self::assertSame(
            '<pre><span class="keyword">SELECT</span> <span class="literal">\'&lt;b&gt;\'</span> '
                . '<span class="comment">-- &amp; &lt;/pre&gt;</span></pre>',
            $dom->saveHTML($pre),
        );
    }

    public function testCodeBeyondTheLimitsOfPcreIsShownAsItIs(): void
    {
        $code = 'SELECT 1';
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $pre = SyntaxHighlighter::buildCode(new \DOMDocument(), $code, 'sql');
        } finally {
            ini_set('pcre.backtrack_limit', (string)$backtrackLimit);
        }

        self::assertSame([[null, $code]], self::pieces($pre));
    }

    /**
     * @return iterable<string, array{string, string, list<array{?string, string}>}>
     */
    public static function codes(): iterable
    {
        yield 'PL/pgSQL' => ['plpgsql', self::COUNT_TO, [
            ['keyword', 'BEGIN'],
            [null, "\n  "],
            ['comment', '-- counts'],
            [null, "\n  "],
            ['keyword', 'RETURN'],
            [null, ' QUERY '],
            ['keyword', 'SELECT'],
            [null, " generate_series(1, maximum);\n"],
            ['keyword', 'END'],
        ]];
        yield 'SQL keywords in any case' => ['sql', 'select Select', [
            ['keyword', 'select'],
            [null, ' '],
            ['keyword', 'Select'],
        ]];
        yield 'SQL literals with doubled quotes' => ['sql', "'it''s' || \"end\"\"s\"", [
            ['literal', "'it''s'"],
            [null, ' || '],
            ['literal', '"end""s"'],
        ]];
        yield 'SQL comments' => ['sql', "/* begin\n */ - 1 -- end", [
            ['comment', "/* begin\n */"],
            [null, ' - 1 '],
            ['comment', '-- end'],
        ]];
        yield 'SQL literal without its end' => ['sql', "'begin\nend", [
            ['literal', "'begin\nend"],
        ]];
        yield 'SQL comment without its end' => ['sql', '/* begin', [
            ['comment', '/* begin'],
        ]];
        yield 'SQL names with keywords in them' => ['sql', "end_date, \$end, endä, äend, 1e5", [
            [null, "end_date, \$end, endä, äend, 1e5"],
        ]];
        yield 'PHP' => ['plphp', "\$class = \"a\\\"b\nc\"; # x\nreturn 'y'; // z\n/* q */ class RETURN", [
            [null, '$class = '],
            ['literal', "\"a\\\"b\nc\""],
            [null, '; '],
            ['comment', '# x'],
            [null, "\n"],
            ['keyword', 'return'],
            [null, ' '],
            ['literal', "'y'"],
            [null, '; '],
            ['comment', '// z'],
            [null, "\n"],
            ['comment', '/* q */'],
            [null, ' '],
            ['keyword', 'class'],
            [null, ' RETURN'],
        ]];
        yield 'Java' => ['pljava', "\"a\\\"b\nreturn 'c' // d\n/* e */ # f", [
            ['literal', '"a\"b'],
            [null, "\n"],
            ['keyword', 'return'],
            [null, ' '],
            ['literal', "'c'"],
            [null, ' '],
            ['comment', '// d'],
            [null, "\n"],
            ['comment', '/* e */'],
            [null, ' # f'],
        ]];
        yield 'Perl' => ['plperl', "my \$s = 'a\\'b\nc'; # d\nreturn @ARGV; // e", [
            ['keyword', 'my'],
            [null, ' $s = '],
            ['literal', "'a\\'b\nc'"],
            [null, '; '],
            ['comment', '# d'],
            [null, "\n"],
            ['keyword', 'return'],
            [null, ' @'],
            ['keyword', 'ARGV'],
            [null, '; // e'],
        ]];
        yield 'Python' => ['plpython3u', "def f():\n    return \"x\"  # c", [
            ['keyword', 'def'],
            [null, " f():\n    "],
            ['keyword', 'return'],
            [null, ' '],
            ['literal', '"x"'],
            [null, '  '],
            ['comment', '# c'],
        ]];
        yield 'Ruby' => ['plruby', "def f\n  'x' # c\nend", [
            ['keyword', 'def'],
            [null, " f\n  "],
            ['literal', "'x'"],
            [null, ' '],
            ['comment', '# c'],
            [null, "\n"],
            ['keyword', 'end'],
        ]];
    }

    /**
     * @return list<array{?string, string}> The class of each span, null for a text.
     */
    private static function pieces(\DOMElement $pre): array
    {
        $pieces = [];

        foreach ($pre->childNodes as $node) {
            $pieces[] = $node instanceof \DOMElement
                ? [$node->getAttribute('class'), $node->textContent]
                : [null, $node->textContent];
        }

        return $pieces;
    }
}
