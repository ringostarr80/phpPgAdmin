<?php

declare(strict_types=1);

namespace Tests\Unit\WebsiteComponents\SyntaxHighlighter;

use PhpPgAdmin\WebsiteComponents\SyntaxHighlighter\Syntax;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Syntax::class)]
final class SyntaxTest extends TestCase
{
    #[DataProvider('programmingLanguages')]
    public function testAProgrammingLanguageHasTheSyntaxOfItsFamily(string $language, Syntax $syntax): void
    {
        self::assertSame($syntax, Syntax::ofProgrammingLanguage($language));
    }

    public function testOtherProgrammingLanguagesHaveNoSyntax(): void
    {
        // Those of PostgreSQL itself, whose functions have no code, and one that the legacy highlighter did not know.
        foreach (['c', 'internal', 'plv8'] as $language) {
            self::assertNull(Syntax::ofProgrammingLanguage($language), $language);
        }
    }

    /**
     * @param list<string> $keywords
     */
    #[DataProvider('keywordsOfTheSyntaxes')]
    public function testASyntaxHasTheKeywordsOfItsLanguage(Syntax $syntax, array $keywords): void
    {
        foreach ($keywords as $keyword) {
            self::assertContains($keyword, $syntax->keywords());
        }
    }

    public function testOnlySqlIgnoresTheCaseOfItsKeywords(): void
    {
        foreach (Syntax::cases() as $syntax) {
            self::assertSame($syntax === Syntax::Sql, $syntax->ignoresCase(), $syntax->name);
        }

        // So that the keywords in the code are found in lower case.
        $keywords = Syntax::Sql->keywords();
        self::assertSame(array_map(strtolower(...), $keywords), $keywords);
    }

    /**
     * The names of the legacy Postgres::$langmap, and plpython3u.
     *
     * @return iterable<string, array{string, Syntax}>
     */
    public static function programmingLanguages(): iterable
    {
        $syntaxes = [
            'java' => Syntax::Java,
            'javau' => Syntax::Java,
            'perl' => Syntax::Perl,
            'perlu' => Syntax::Perl,
            'php' => Syntax::Php,
            'phpu' => Syntax::Php,
            'plj' => Syntax::Java,
            'pljava' => Syntax::Java,
            'pljavau' => Syntax::Java,
            'plju' => Syntax::Java,
            'plperl' => Syntax::Perl,
            'plperlu' => Syntax::Perl,
            'plpgsql' => Syntax::Sql,
            'plphp' => Syntax::Php,
            'plphpu' => Syntax::Php,
            'plpython' => Syntax::Python,
            'plpython3u' => Syntax::Python,
            'plpythonu' => Syntax::Python,
            'plruby' => Syntax::Ruby,
            'plrubyu' => Syntax::Ruby,
            'python' => Syntax::Python,
            'pythonu' => Syntax::Python,
            'ruby' => Syntax::Ruby,
            'rubyu' => Syntax::Ruby,
            'sql' => Syntax::Sql,
        ];

        foreach ($syntaxes as $language => $syntax) {
            yield $language => [$language, $syntax];
        }
    }

    /**
     * The first and the last keyword of each list, and one that its code uses most.
     *
     * @return iterable<string, array{Syntax, list<string>}>
     */
    public static function keywordsOfTheSyntaxes(): iterable
    {
        yield 'Java' => [Syntax::Java, ['abstract', 'return', 'while']];
        yield 'Perl' => [Syntax::Perl, ['ARGV', 'my', 'y']];
        yield 'PHP' => [Syntax::Php, ['__CLASS__', 'function', 'xor']];
        yield 'Python' => [Syntax::Python, ['and', 'def', 'yield']];
        yield 'Ruby' => [Syntax::Ruby, ['alias', 'end', 'yield']];
        yield 'SQL' => [Syntax::Sql, ['abort', 'select', 'zone']];
    }
}
