<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\Website\Index;
use PHPUnit\Framework\Attributes\{CoversMethod, DataProvider};
use PHPUnit\Framework\TestCase;
use Tests\Support\PageBody;

#[CoversMethod(Index::class, 'buildHtmlBody')]
#[CoversMethod(Index::class, 'detailPage')]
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

    #[DataProvider('pagesOfTheApp')]
    public function testTheDetailFrameShowsThePageItIsGiven(string $page): void
    {
        $_GET = ['detail' => $page];

        self::assertSame($page, self::child('iframe', 'detail')->getAttribute('src'));
    }

    #[DataProvider('otherPages')]
    public function testTheDetailFrameShowsTheIntroductionInsteadOfAnotherPage(string $page): void
    {
        $_GET = ['detail' => $page];

        self::assertSame('intro.php', self::child('iframe', 'detail')->getAttribute('src'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesOfTheApp(): iterable
    {
        yield 'with its query' => ['roles.php?server=127.0.0.1%3A5432%3Aallow&subject=server'];
        yield 'without a query' => ['servers.php'];
        yield 'with a dash in its name' => ['server-logout.php?server=127.0.0.1%3A5432%3Aallow'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherPages(): iterable
    {
        yield 'none' => [''];
        yield 'of another site' => ['https://example.org/roles.php'];
        yield 'of another directory' => ['js/roles.php'];
        yield 'below a page' => ['roles.php/servers.php'];
        yield 'not of PHP' => ['roles.html'];
        yield 'missing' => ['missing.php'];
        yield 'the frames' => ['index.php'];
        yield 'the frames with a page' => ['index.php?detail=roles.php'];
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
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
