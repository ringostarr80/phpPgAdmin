<?php

declare(strict_types=1);

namespace Tests\Unit\Website;

use PhpPgAdmin\Website\HistoryDelete;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\PageBody;

#[CoversMethod(HistoryDelete::class, 'buildHtmlBody')]
final class HistoryDeleteTest extends TestCase
{
    private const SERVER_ID = '127.0.0.1:5432:allow';

    private const DATABASE = 'postgres';

    private const QUERY_ID = '1731751200.1';

    private const QUERY = 'SELECT 1 < 2 AS "R&D"';

    public function testThePageAsksWhetherToRemoveTheQuery(): void
    {
        $body = self::body();

        self::assertSame('Delete from history', PageBody::onlyElement($body, 'h3')->textContent);
        self::assertSame(
            'Really remove this request from history?',
            PageBody::onlyElement($body, 'p')->textContent,
        );
        self::assertSame(self::QUERY, PageBody::onlyElement($body, 'pre')->textContent);
    }

    public function testThePageIsEmptyWhenTheHistoryDoesNotHaveTheQuery(): void
    {
        // Like a query that was removed in another window.
        $_GET['queryid'] = '1731751200.2';

        self::assertSame(0, self::body()->childElementCount);
    }

    public function testTheFormPostsToTheUrlOfThePageWhichTellsTheDatabase(): void
    {
        $form = self::form();

        self::assertSame('post', $form->getAttribute('method'));
        self::assertFalse($form->hasAttribute('action'));
        self::assertSame(
            [['queryid', self::QUERY_ID], ['server', self::SERVER_ID]],
            PageBody::hiddenFields($form),
        );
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
            'database' => self::DATABASE,
            'queryid' => self::QUERY_ID,
            'server' => self::SERVER_ID,
        ];
        $_POST = [];
        $_SESSION = [
            'history' => [
                self::SERVER_ID => [
                    self::DATABASE => [
                        self::QUERY_ID => ['paginate' => 'f', 'query' => self::QUERY],
                    ],
                ],
            ],
        ];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    private static function body(): \DOMElement
    {
        return PageBody::of(HistoryDelete::class);
    }

    private static function form(): \DOMElement
    {
        return PageBody::onlyElement(self::body(), 'form');
    }
}
