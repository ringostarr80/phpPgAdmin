<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\Website\HistoryClear;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\PageBody;

#[CoversMethod(HistoryClear::class, 'buildHtmlBody')]
final class HistoryClearTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    public function testThePageAsksWhetherToClearTheHistory(): void
    {
        $body = self::body();

        self::assertSame('Clear history', PageBody::onlyElement($body, 'h3')->textContent);
        self::assertSame('Really clear history?', PageBody::onlyElement($body, 'p')->textContent);
    }

    public function testTheFormPostsToTheUrlOfThePageWhichTellsTheDatabase(): void
    {
        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertFalse($form->hasAttribute('action'));
        self::assertSame([['server', self::SERVER_ID]], PageBody::hiddenFields($form));
    }

    public function testTheFormIsSentByOneOfTheTwoAnswers(): void
    {
        $form = self::form();
        $answers = array_map(
            static fn (\DOMElement $button): array => [$button->getAttribute('name'), $button->getAttribute('value')],
            PageBody::query($form, './/input[@type="submit"]'),
        );

        self::assertSame([['yes', 'Yes'], ['no', 'No']], $answers);
        // Keeps the buttons apart.
        self::assertSame(' ', $form->textContent);
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [
            'database' => 'postgres',
            'server' => self::SERVER_ID,
        ];
        $_POST = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }

    private static function body(): \DOMElement
    {
        return PageBody::of(HistoryClear::class);
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(self::body(), 'form');
    }
}
