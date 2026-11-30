<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\Website\Index;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\PageBody;

#[CoversMethod(Index::class, 'buildHtmlBody')]
final class IndexTest extends TestCase
{
    public function testTheBodyFillsTheWindow(): void
    {
        self::assertSame(
            'position: absolute; top: 0; bottom: 0; left: 0; right: 0;',
            self::body()->getAttribute('style'),
        );
    }

    public function testTheBrowserTreeTheSeparatorAndTheDetailFrameStandSideBySide(): void
    {
        $row = self::row();

        self::assertSame('display: flex; height: 100%;', $row->getAttribute('style'));
        self::assertSame(
            ['browser', 'separator', 'detail'],
            array_map(
                static fn (\DOMElement $child): string => $child->getAttribute('id'),
                PageBody::query($row, './*'),
            ),
        );
    }

    public function testTheBrowserTreeIsAsWideAsTheConfigurationSays(): void
    {
        // The default of Config::leftWidth(), as the test configuration leaves left_width out.
        self::assertSame(
            [
                'frameborder' => '0',
                'id' => 'browser',
                'name' => 'browser',
                'src' => 'browser.php',
                'style' => 'width: 200px;',
                'title' => 'browser',
            ],
            self::attributes(self::child('iframe', 'browser')),
        );
    }

    public function testTheSeparatorCanBeDragged(): void
    {
        self::assertSame(
            [
                'id' => 'separator',
                'style' => 'width: 3px; background-color: #AAA; cursor: ew-resize;',
            ],
            self::attributes(self::child('div', 'separator')),
        );
    }

    public function testTheDetailFrameShowsTheIntroduction(): void
    {
        self::assertSame(
            [
                'frameborder' => '0',
                'id' => 'detail',
                'name' => 'detail',
                'src' => 'intro.php',
                'style' => 'width: 100%;',
            ],
            self::attributes(self::child('iframe', 'detail')),
        );
    }

    private static function body(): \DOMElement
    {
        return PageBody::of(Index::class);
    }

    /**
     * The row that holds the frames and the separator between them.
     */
    private static function row(): \DOMElement
    {
        $rows = PageBody::query(self::body(), './div');
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private static function child(string $tagName, string $id): \DOMElement
    {
        $children = PageBody::query(self::row(), "./{$tagName}[@id=\"{$id}\"]");
        self::assertCount(1, $children);

        return $children[0];
    }

    /**
     * @return array<string, string> The attributes, sorted by name.
     */
    private static function attributes(\DOMElement $element): array
    {
        $attributes = [];

        foreach ($element->attributes as $attribute) {
            $attributes[$attribute->nodeName] = (string)$attribute->nodeValue;
        }

        ksort($attributes);

        return $attributes;
    }
}
