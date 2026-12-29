<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use PhpPgAdmin\Database\Placeholders;
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;

#[CoversClass(Placeholders::class)]
final class PlaceholdersTest extends TestCase
{
    #[TestWith(["RETURN j ? 'a'", "RETURN j ?? 'a'"])]
    #[TestWith(["RETURN j ?| ARRAY['a']", "RETURN j ??| ARRAY['a']"])]
    #[TestWith(['RETURN a ??? b', 'RETURN a ?????? b'])]
    #[TestWith(['RETURN n[:a]', 'RETURN n[: a]'])]
    #[TestWith(['RETURN n[1:2]', 'RETURN n[1: 2]'])]
    #[TestWith(['RETURN n[a:_b]', 'RETURN n[a: _b]'])]
    #[TestWith(['RETURN n[$1:$2]', 'RETURN n[$1:$2]'])]
    #[TestWith(['RETURN a::text', 'RETURN a::text'])]
    #[TestWith(['RETURN f(a := 1)', 'RETURN f(a := 1)'])]
    public function testOperatorsAndSlicesAreNoPlaceholders(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    #[TestWith(["RETURN 'HH24:MI?'"])]
    #[TestWith(["RETURN 'it''s :a?'"])]
    #[TestWith(["RETURN '\\d+ :a?'"])]
    #[TestWith(["RETURN E'\\' :a?'"])]
    #[TestWith(["RETURN e'\\\\' || E'\\\\'' :a?'"])]
    #[TestWith(["RETURN E'it''s \\\\'"])]
    #[TestWith(["RETURN U&'\\003F ''?:a'"])]
    #[TestWith(["RETURN u&'!'' ?\\' UESCAPE '!'"])]
    #[TestWith(['RETURN "a?:b"'])]
    #[TestWith(['RETURN "a""?:b"'])]
    #[TestWith(['RETURN U&"\\0061""?:b"'])]
    #[TestWith(["RETURN U&\"!0061?\\\" UESCAPE '!'"])]
    public function testStringsAndQuotedIdentifiersStayAsTheyAre(string $sql): void
    {
        self::assertSame($sql, Placeholders::escape($sql));
    }

    /**
     * Before PHP 8.4, PDO takes the quote after the backslash for a part of the string.
     */
    #[TestWith(["RETURN '\\' || ':a'", "RETURN  U&'\\\\' || ':a'"])]
    #[TestWith(["RETURN 'a\\b\\''?'", "RETURN  U&'a\\\\b\\\\''?'"])]
    #[TestWith(['RETURN "a\\" || \':a\'', 'RETURN  U&"a\\\\" || \':a\''])]
    #[TestWith(['RETURN "a\\""?"', 'RETURN  U&"a\\\\""?"'])]
    public function testABackslashBeforeAQuoteIsWrittenWithUnicodeEscapes(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    /**
     * Before PHP 8.4, PDO does not know dollar quotes.
     */
    #[TestWith(['RETURN $$it\'s :a?$$', "RETURN  'it''s :a?'"])]
    #[TestWith(["RETURN \$\$a\n?\$\$", "RETURN  'a\n?'"])]
    #[TestWith(['RETURN $a1$ $$ ?$b$ $a1$', "RETURN  ' \$\$ ?\$b\$ '"])]
    #[TestWith(['RETURN $ü$?$ü$', "RETURN  '?'"])]
    #[TestWith(['RETURN $$\\$$', "RETURN   U&'\\\\'"])]
    #[TestWith(['RETURN $$$$ || $$?$$', "RETURN  '' ||  '?'"])]
    #[TestWith(["RETURN 'a'\$\$b\$\$", "RETURN 'a' 'b'"])]
    public function testStringsInDollarsGetQuotes(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    #[TestWith(['RETURN a$b$ ? c$b$', 'RETURN a$b$ ?? c$b$'])]
    #[TestWith(['RETURN ü$$ ? 1$$', 'RETURN ü$$ ?? 1$$'])]
    #[TestWith(["RETURN name'\\' :a'", "RETURN name U&'\\\\' : a'"])]
    public function testDollarsAndLettersAtTheEndOfAWordStartNoString(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    #[TestWith(["RETURN a -- it's :a?\n + 1", "RETURN a  \n + 1"])]
    #[TestWith(["RETURN a -- it's :a?\r\n + 1", "RETURN a  \r\n + 1"])]
    #[TestWith(["RETURN a/* it's :a? */+ 1", 'RETURN a + 1'])]
    #[TestWith(["RETURN a/** /* it's */ * / :a? **/+ 1", 'RETURN a + 1'])]
    #[TestWith(["RETURN '-- ?' || '/*' || '*/'", "RETURN '-- ?' || '/*' || '*/'"])]
    #[TestWith(['RETURN a - b / c * d', 'RETURN a - b / c * d'])]
    public function testCommentsAreGone(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    public function testSqlThatPhpCannotReadIsRefused(): void
    {
        $jit = (string)ini_set('pcre.jit', '0');
        $backtrackLimit = (string)ini_set('pcre.backtrack_limit', '1');

        try {
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage('Cannot read the SQL: Backtrack limit exhausted.');

            Placeholders::escape('RETURN $$a long string$$');
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }
}
