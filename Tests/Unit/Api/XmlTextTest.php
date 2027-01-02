<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PhpPgAdmin\Api\XmlText;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider};
use PHPUnit\Framework\TestCase;

#[CoversClass(XmlText::class)]
final class XmlTextTest extends TestCase
{
    #[DataProvider('forbiddenTexts')]
    public function testForbiddenCharactersAreReplaced(string $text, string $expected): void
    {
        self::assertSame($expected, XmlText::replaceForbidden($text));
    }

    #[DataProvider('allowedTexts')]
    public function testAllowedTextsStayTheSame(string $text): void
    {
        self::assertSame($text, XmlText::replaceForbidden($text));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbiddenTexts(): array
    {
        return [
            'bytes that are not UTF-8' => ["b\xFCro", "b\u{FFFD}ro"],
            'control characters before the space' => ["a\x0E\x1B\x1Fb", "a\u{FFFD}\u{FFFD}\u{FFFD}b"],
            'control characters before the tab' => ["a\x01\x08b", "a\u{FFFD}\u{FFFD}b"],
            'control characters between the line breaks' => ["a\x0B\x0Cb", "a\u{FFFD}\u{FFFD}b"],
            'next to characters that XML escapes' => ["<a>\x1B&amp;\"'", "<a>\u{FFFD}&amp;\"'"],
            'noncharacters' => ["a\u{FFFE}\u{FFFF}b", "a\u{FFFD}\u{FFFD}b"],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedTexts(): array
    {
        return [
            'characters around the forbidden ones' => ["a \u{7F}\u{85}\u{D7FF}\u{E000}\u{FFFD}\u{10000}\u{10FFFF}"],
            'characters that XML escapes' => ['a <b> & "c" \'d\''],
            'empty' => [''],
            'texts that look escaped' => ['&amp; &lt; &quot; &#039; &#39; &apos; &#x1B; &amp;amp; &nbsp;'],
            'umlauts' => ['büro'],
            'white space' => ["a\tb\nc\r\nd"],
        ];
    }
}
