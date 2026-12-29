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
    #[TestWith(["RETURN u&'!!'' ?\\d' UESCAPE '!'"])]
    #[TestWith(["RETURN U&'\\\\' || '!'"])]
    #[TestWith(["RETURN U&'\\\\' UESCAPE E'\\\\'"])]
    #[TestWith(['RETURN "a?:b"'])]
    #[TestWith(['RETURN "a""?:b"'])]
    #[TestWith(['RETURN U&"\\0061""?:b"'])]
    #[TestWith(['RETURN U&"--\\\\"'])]
    #[TestWith(["RETURN U&\"!0061?\\d'\" UESCAPE '!'"])]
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
     * With another escape character, a backslash is one like any other for PostgreSQL.
     */
    #[TestWith(["RETURN U&'a\\' UESCAPE '!'", "RETURN U&'a!005C' UESCAPE '!'"])]
    #[TestWith(["RETURN u&'\\d!0061!!\\''?' uescape'!'", "RETURN u&'!005Cd!0061!!!005C''?' uescape'!'"])]
    #[TestWith(["RETURN U&'\\' UESCAPE E'?' || '\\'", "RETURN U&'?005C' UESCAPE E'?' ||  U&'\\\\'"])]
    #[TestWith(["RETURN U&'a' -- it's ?\n'\\' UESCAPE '!'", "RETURN U&'a!005C' UESCAPE '!'"])]
    #[TestWith([
        "RETURN U&'\\'/* it's */-- ?\n UESCAPE -- it's\n /* ? */'!'",
        "RETURN U&'!005C'/**/ \n UESCAPE  \n /**/'!'",
    ])]
    #[TestWith(["RETURN U&\"a\\\" UESCAPE '!'", "RETURN U&\"a!005C\" UESCAPE '!'"])]
    #[TestWith(["RETURN U&\"--\\d\\\"\"?\" UESCAPE '!'", "RETURN U&\"--!005Cd!005C\"\"?\" UESCAPE '!'"])]
    public function testABackslashBeforeAQuoteIsWrittenWithTheEscapeCharacter(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    /**
     * The escape character before the backslash must not become a pair with the one of the new escape.
     */
    public function testAnInvalidUnicodeEscapeStaysInvalid(): void
    {
        self::assertSame(
            "RETURN U&'a!\\\\' UESCAPE '!'",
            Placeholders::escape("RETURN U&'a!\\' UESCAPE '!'"),
        );
    }

    /**
     * PostgreSQL reads a string after a line break as a part of the one before it, so it has no letters of its own.
     */
    #[TestWith(["RETURN 'a'\n'b?'", "RETURN 'a'\n'b?'"])]
    #[TestWith(["RETURN 'a'\n'b\\'", "RETURN  U&'a'\n'b\\\\'"])]
    #[TestWith(["RETURN 'a\\'\r\n\t 'b'\n'c'", "RETURN  U&'a\\\\'\r\n\t 'b'\n'c'"])]
    #[TestWith(["RETURN 'a' -- it's ?\n -- ?\r'b\\'", "RETURN  U&'a' \n \r'b\\\\'"])]
    #[TestWith(["RETURN '--'\n'''--\\'", "RETURN  U&'--'\n'''--\\\\'"])]
    #[TestWith(["RETURN E'\\''\n'b\\'?\\\\\\'\\n\\\\'", "RETURN E''''\n'b''?\\\\''\\n\\\\'"])]
    #[TestWith(["RETURN e'a'-- it's ?\n'\\'?'", "RETURN e'a'\n'''?'"])]
    #[TestWith(["RETURN U&'a' -- it's ?\n'\\?' UESCAPE '!'", "RETURN U&'a\\?' UESCAPE '!'"])]
    #[TestWith(["RETURN u&'\\'\n'\\'\r\n'''\n'''\n'b'", "RETURN u&'\\\\''\n''b'"])]
    #[TestWith(["RETURN U&'!'\n'!\\' UESCAPE '!'", "RETURN U&'!!!005C' UESCAPE '!'"])]
    #[TestWith(["RETURN U&\"'\n'\"", "RETURN U&\"'\n'\""])]
    #[TestWith(["RETURN E'a'\n|| '\\'", "RETURN E'a'\n||  U&'\\\\'"])]
    #[TestWith(["RETURN 'a'\n|| E'\\'' || '\\'", "RETURN 'a'\n|| E'\\'' ||  U&'\\\\'"])]
    public function testAStringThatGoesOnInAnotherLineStaysOneString(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    /**
     * After an N, PostgreSQL takes no Unicode escapes, but N'a' is short for NCHAR 'a'.
     */
    #[TestWith(["RETURN N'a\\'", "RETURN NCHAR  U&'a\\\\'"])]
    #[TestWith(["RETURN n'a'\n'b\\'", "RETURN NCHAR  U&'a'\n'b\\\\'"])]
    #[TestWith(['RETURN n - N - n', 'RETURN n - N - n'])]
    public function testNationalStringsHaveTheirKeyword(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    #[TestWith(["RETURN U&'a' UESCAPE '\\'", "RETURN U&'a' UESCAPE  E'\\\\'"])]
    #[TestWith(["RETURN U&'a' uescape'\\' || '\\'", "RETURN U&'a' uescape E'\\\\' ||  U&'\\\\'"])]
    #[TestWith(["RETURN U&'a' UESCAPE '!' || '\\'", "RETURN U&'a' UESCAPE '!' ||  U&'\\\\'"])]
    #[TestWith(["RETURN U&'a' UESCAPE/* it's ? */'\\'", "RETURN U&'a' UESCAPE E'\\\\'"])]
    #[TestWith(["RETURN U&'a' UESCAPE -- it's\n /* ? */ '\\' || '\\'", "RETURN U&'a' UESCAPE  E'\\\\' ||  U&'\\\\'"])]
    public function testTheEscapeCharacterHasNoUnicodeEscapes(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    /**
     * Before PHP 8.4, PDO does not know dollar quotes.
     */
    #[TestWith(['RETURN $$it\'s :a?$$', "RETURN /**/'it''s :a?'/**/"])]
    #[TestWith(["RETURN \$\$a\n?\$\$", "RETURN /**/'a\n?'/**/"])]
    #[TestWith(['RETURN $a1$ $$ ?$b$ $a1$', "RETURN /**/' \$\$ ?\$b\$ '/**/"])]
    #[TestWith(['RETURN $ü$?$ü$', "RETURN /**/'?'/**/"])]
    #[TestWith(['RETURN $$\\$$', "RETURN /**/ U&'\\\\'/**/"])]
    #[TestWith(['RETURN $$$$ || $$?$$', "RETURN /**/''/**/ || /**/'?'/**/"])]
    public function testStringsInDollarsGetQuotes(string $sql, string $expected): void
    {
        self::assertSame($expected, Placeholders::escape($sql));
    }

    /**
     * PostgreSQL refuses two strings with nothing between them that it could join them over.
     */
    #[TestWith(["RETURN 'a'\$\$b\$\$", "RETURN 'a'/**/'b'/**/"])]
    #[TestWith(["RETURN 'a'\n\$\$b\$\$", "RETURN 'a'\n/**/'b'/**/"])]
    #[TestWith(["RETURN \$\$a\$\$'b'", "RETURN /**/'a'/**/'b'"])]
    #[TestWith(["RETURN \$\$a\$\$\n'b'", "RETURN /**/'a'/**/\n'b'"])]
    #[TestWith(["RETURN 'a' /* b */\n'c'", "RETURN 'a' /**/\n'c'"])]
    #[TestWith(["RETURN 'a'\n/* b */ -- c\n'd'", "RETURN 'a'\n/**/  \n'd'"])]
    #[TestWith(["RETURN E'a'/* b */\n'c'", "RETURN E'a'/**/\n'c'"])]
    #[TestWith(["RETURN U&'a'/* b */\n'c'", "RETURN U&'a'/**/\n'c'"])]
    public function testStringsThatPostgreSqlDoesNotJoinStayApart(string $sql, string $expected): void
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
    #[TestWith(["RETURN a/* it's :a? */+ 1", 'RETURN a/**/+ 1'])]
    #[TestWith(["RETURN a/** /* it's */ * / :a? **/+ 1", 'RETURN a/**/+ 1'])]
    #[TestWith(["RETURN a //* it's :a? */ 1", 'RETURN a //**/ 1'])]
    #[TestWith(["RETURN '-- ?' || '/*' || '*/'", "RETURN '-- ?' || '/*' || '*/'"])]
    #[TestWith(['RETURN a - b / c * d', 'RETURN a - b / c * d'])]
    public function testTheTextsOfCommentsAreGone(string $sql, string $expected): void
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
