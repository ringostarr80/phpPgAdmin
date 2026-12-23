<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Schemas;

use PhpPgAdmin\Api\Schemas\Tree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Tree::class)]
final class TreeTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    /**
     * Names that the URLs have to encode.
     */
    private const DATABASE = 'R&D';

    private const SCHEMA = 'my "schema"';

    /**
     * Label, icon and page of the nodes, in the order of the legacy Misc::getNavTabs('schema'). A list, because phpcbf
     * sorts the keys of keyed arrays.
     */
    private const NODES = [
        ['Tables', 'Tables', 'tables.php'],
        ['Views', 'Views', 'views.php'],
        ['Sequences', 'Sequences', 'sequences.php'],
        ['Functions', 'Functions', 'functions.php'],
        ['Full Text Search', 'Fts', 'fulltext.php'],
        ['Domains', 'Domains', 'domains.php'],
        ['Aggregates', 'Aggregates', 'aggregates.php'],
        ['Types', 'Types', 'types.php'],
        ['Operators', 'Operators', 'operators.php'],
        ['Op Classes', 'OperatorClasses', 'opclasses.php'],
        ['Conversions', 'Conversions', 'conversions.php'],
    ];

    public function testOneNodePerSectionThatOpensItsPageAndLoadsItsNodesFromIt(): void
    {
        $expectedNodes = [];

        foreach (self::NODES as [$label, $icon, $page]) {
            $expectedNodes[] = [
                'action' => "{$page}?database=R%26D&schema=my+%22schema%22&server=127.0.0.1%3A5432%3Aallow"
                    . '&subject=schema',
                'icon' => "images/themes/default/{$icon}.png",
                'openicon' => "images/themes/default/{$icon}.png",
                'src' => "{$page}?action=tree&database=R%26D&schema=my+%22schema%22&server=127.0.0.1%3A5432%3Aallow"
                    . '&subject=schema',
                'text' => $label,
            ];
        }

        self::assertSame(
            $expectedNodes,
            self::nodes(Tree::buildXmlTree(self::SERVER_ID, self::DATABASE, self::SCHEMA, showAdvanced: true)),
        );
    }

    public function testWithoutShowAdvancedTheNodesFromAggregatesToConversionsAreHidden(): void
    {
        self::assertSame(
            ['Tables', 'Views', 'Sequences', 'Functions', 'Full Text Search', 'Domains'],
            array_column(
                self::nodes(Tree::buildXmlTree(self::SERVER_ID, self::DATABASE, self::SCHEMA, showAdvanced: false)),
                'text',
            ),
        );
    }

    public function testDocument(): void
    {
        $dom = Tree::buildXmlTree(self::SERVER_ID, self::DATABASE, self::SCHEMA, showAdvanced: false);

        self::assertSame('tree', $dom->documentElement?->tagName);
        self::assertStringStartsWith('<?xml version="1.0" encoding="utf-8"?>', (string)$dom->saveXML());
    }

    /**
     * The attributes of the child nodes of the root node, sorted by name.
     *
     * @return list<array<string, string>>
     */
    private static function nodes(\DOMDocument $dom): array
    {
        $root = $dom->documentElement;
        self::assertInstanceOf(\DOMElement::class, $root);

        $nodes = [];

        foreach ($root->childNodes as $child) {
            self::assertInstanceOf(\DOMElement::class, $child);
            self::assertSame('tree', $child->tagName);
            self::assertFalse($child->hasChildNodes(), 'The nodes load their child nodes from their page.');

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
