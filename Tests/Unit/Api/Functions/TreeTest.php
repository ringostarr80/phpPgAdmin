<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Functions;

use PhpPgAdmin\Api\Functions\Tree;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature, Volatility};
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Tree::class)]
final class TreeTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    private const DATABASE = 'ppa_test_database';

    public function testOneLeafPerFunctionThatLeadsToItsProperties(): void
    {
        $dom = Tree::buildXmlTree(
            [
                self::routine(16_384, 'add_numbers', 'integer, integer', 'Adds numbers'),
                self::routine(16_385, 'refresh', schema: 'other'),
            ],
            self::SERVER_ID,
            self::DATABASE,
        );

        self::assertSame(
            [
                [
                    'action' => 'redirect.php?' . http_build_query([
                        'action' => 'properties',
                        'database' => self::DATABASE,
                        'function' => 'add_numbers (integer, integer)',
                        'function_oid' => '16384',
                        'schema' => 'public',
                        'server' => self::SERVER_ID,
                        'subject' => 'function',
                    ]),
                    'icon' => 'images/themes/default/Function.png',
                    'openicon' => 'images/themes/default/Function.png',
                    'text' => 'add_numbers (integer, integer)',
                    'tooltip' => 'Adds numbers',
                ],
                [
                    // Like the legacy Misc::printTreeXML(), which left out an empty tooltip.
                    'action' => 'redirect.php?' . http_build_query([
                        'action' => 'properties',
                        'database' => self::DATABASE,
                        'function' => 'refresh ()',
                        'function_oid' => '16385',
                        'schema' => 'other',
                        'server' => self::SERVER_ID,
                        'subject' => 'function',
                    ]),
                    'icon' => 'images/themes/default/Function.png',
                    'openicon' => 'images/themes/default/Function.png',
                    'text' => 'refresh ()',
                ],
            ],
            self::leaves($dom),
        );
    }

    public function testWithoutFunctionsTheTreeSaysSo(): void
    {
        $dom = Tree::buildXmlTree([], self::SERVER_ID, self::DATABASE);

        // Same node as the legacy Misc::printTreeXML(): clicking it reloads the parent node.
        self::assertSame(
            [
                [
                    'icon' => 'images/themes/default/ObjectNotFound.png',
                    'onaction' => 'tree.getSelected().getParent().reload()',
                    'text' => 'No objects found.',
                ],
            ],
            self::leaves($dom),
        );
    }

    public function testDocument(): void
    {
        $dom = Tree::buildXmlTree([self::routine(16_384, 'one')], self::SERVER_ID, self::DATABASE);

        self::assertSame('tree', $dom->documentElement?->tagName);
        self::assertStringStartsWith('<?xml version="1.0" encoding="utf-8"?>', (string)$dom->saveXML());
    }

    public function testNamesAndCommentsAreEscaped(): void
    {
        $dom = Tree::buildXmlTree([self::routine(16_384, 'f<"&>', comment: 'a <b> & "c"')], '', '');

        $xml = (string)$dom->saveXML();
        self::assertStringContainsString('text="f&lt;&quot;&amp;&gt; ()"', $xml);
        self::assertStringContainsString('tooltip="a &lt;b&gt; &amp; &quot;c&quot;"', $xml);
        self::assertSame('a <b> & "c"', self::leaves($dom)[0]['tooltip'] ?? null);
    }

    /**
     * The attributes of the child nodes of the root node, sorted by name.
     *
     * @return array<array<string, string>>
     */
    private static function leaves(\DOMDocument $dom): array
    {
        $root = $dom->documentElement;
        self::assertInstanceOf(\DOMElement::class, $root);

        $leaves = [];

        foreach ($root->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }

            self::assertSame('tree', $child->tagName);
            self::assertFalse($child->hasChildNodes(), 'Functions have no child nodes.');

            $attributes = [];

            foreach ($child->attributes as $attribute) {
                $attributes[$attribute->name] = $attribute->value;
            }

            ksort($attributes);
            $leaves[] = $attributes;
        }

        return $leaves;
    }

    private static function routine(
        int $oid,
        string $name,
        string $argumentTypes = '',
        string $comment = '',
        string $schema = 'public',
    ): Routine {
        return new Routine(
            oid: $oid,
            signature: new Signature(schema: $schema, name: $name, argumentTypes: $argumentTypes),
            returns: 'integer',
            owner: 'alice',
            implementation: new Implementation(language: 'sql', source: 'SELECT 1'),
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
