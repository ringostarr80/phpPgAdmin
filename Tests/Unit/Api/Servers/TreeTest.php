<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Servers;

use PhpPgAdmin\Api\Servers\Tree;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider};
use PHPUnit\Framework\TestCase;

#[CoversClass(Tree::class)]
final class TreeTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    public function testOneNodePerDatabaseThatLeadsToItsPages(): void
    {
        $dom = Tree::buildDatabasesTree(
            [
                ['datname' => 'postgres', 'datcomment' => 'default administrative connection database'],
                ['datname' => 'shop & "more"', 'datcomment' => ''],
            ],
            self::SERVER_ID,
        );

        self::assertSame(
            [
                [
                    'action' => 'redirect.php?database=postgres&server=127.0.0.1%3A5432%3Aallow&subject=database',
                    'icon' => 'images/themes/default/Database.png',
                    'openicon' => 'images/themes/default/Database.png',
                    'src' => 'database.php?database=postgres&server=127.0.0.1%3A5432%3Aallow&subject=database'
                        . '&action=tree',
                    'text' => 'postgres',
                    'tooltip' => 'default administrative connection database',
                ],
                [
                    'action' => 'redirect.php?database=shop+%26+%22more%22&server=127.0.0.1%3A5432%3Aallow'
                        . '&subject=database',
                    'icon' => 'images/themes/default/Database.png',
                    'openicon' => 'images/themes/default/Database.png',
                    'src' => 'database.php?database=shop+%26+%22more%22&server=127.0.0.1%3A5432%3Aallow'
                        . '&subject=database&action=tree',
                    'text' => 'shop & "more"',
                    'tooltip' => '',
                ],
            ],
            self::nodes($dom),
        );
    }

    public function testDocument(): void
    {
        $dom = Tree::buildDatabasesTree([['datname' => 'postgres', 'datcomment' => '']], self::SERVER_ID);

        self::assertSame('tree', $dom->documentElement?->tagName);
        // One line per node.
        self::assertStringStartsWith(
            '<?xml version="1.0" encoding="utf-8"?>' . "\n<tree>\n  <tree text=\"postgres\" ",
            (string)$dom->saveXML(),
        );
    }

    public function testNamesAndCommentsAreEscaped(): void
    {
        $dom = Tree::buildDatabasesTree([['datname' => 'd<"&>', 'datcomment' => 'a <b> & "c"']], self::SERVER_ID);

        $xml = (string)$dom->saveXML();
        self::assertStringContainsString('text="d&lt;&quot;&amp;&gt;"', $xml);
        self::assertStringContainsString('tooltip="a &lt;b&gt; &amp; &quot;c&quot;"', $xml);
    }

    /**
     * Checks the values in the document and not only the XML, because newer versions of libxml2 replace some of the
     * characters themselves when they write it.
     */
    #[DataProvider('textsThatXmlForbids')]
    public function testTextsThatXmlForbidsKeepTheOtherDatabases(string $text, string $shown, string $encoded): void
    {
        $dom = Tree::buildDatabasesTree(
            [
                ['datname' => $text, 'datcomment' => $text],
                ['datname' => 'postgres', 'datcomment' => ''],
            ],
            self::SERVER_ID,
        );

        $nodes = self::nodes($dom);
        self::assertSame([$shown, 'postgres'], array_column($nodes, 'text'));
        self::assertSame([$shown, ''], array_column($nodes, 'tooltip'));
        // The links lead to the database, so they keep its exact name.
        self::assertStringStartsWith("redirect.php?database=$encoded&", $nodes[0]['action']);
        self::assertStringStartsWith("database.php?database=$encoded&", $nodes[0]['src']);

        $loaded = new \DOMDocument();
        self::assertTrue($loaded->loadXML((string)$dom->saveXML(), LIBXML_NOBLANKS));
        self::assertSame($nodes, self::nodes($loaded));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function textsThatXmlForbids(): array
    {
        return [
            'bytes that are not UTF-8' => ["b\xFCro", "b\u{FFFD}ro", 'b%FCro'],
            'escape character' => ["na\x1Bme", "na\u{FFFD}me", 'na%1Bme'],
            'noncharacter' => ["na\u{FFFE}me", "na\u{FFFD}me", 'na%EF%BF%BEme'],
        ];
    }

    /**
     * The attributes of the child nodes of the root node, sorted by name.
     *
     * @return array<array<string, string>>
     */
    private static function nodes(\DOMDocument $dom): array
    {
        $root = $dom->documentElement;
        self::assertInstanceOf(\DOMElement::class, $root);

        $nodes = [];

        foreach ($root->childNodes as $child) {
            self::assertInstanceOf(\DOMElement::class, $child);
            self::assertSame('tree', $child->tagName);

            $attributes = [];

            foreach ($child->attributes as $attribute) {
                $attributes[$attribute->name] = $attribute->value;
            }

            ksort($attributes);
            $nodes[] = $attributes;
        }

        return $nodes;
    }
}
