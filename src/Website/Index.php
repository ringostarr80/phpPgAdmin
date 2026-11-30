<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use PhpPgAdmin\{Config, Website};
use PhpPgAdmin\Infrastructure\Http\RequestParameter;

final class Index extends Website
{
    private const string INTRODUCTION = 'intro.php';

    /**
     * The frames of the browser tree and of the pages, which belong to no server.
     */
    #[\Override]
    public static function requiresServerLogin(): bool
    {
        return false;
    }

    #[\Override]
    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $body = parent::buildHtmlBody($dom);
        $body->setAttribute('style', 'position: absolute; top: 0; bottom: 0; left: 0; right: 0;');

        $div = $dom->createElement('div');
        $div->setAttribute('style', 'display: flex; height: 100%;');

        $leftWidth = Config::leftWidth();
        $browserIFrame = $dom->createElement('iframe');
        $browserIFrame->setAttribute('src', 'browser.php');
        $browserIFrame->setAttribute('style', "width: {$leftWidth}px;");
        $browserIFrame->setAttribute('title', 'browser');
        $browserIFrame->setAttribute('name', 'browser');
        $browserIFrame->setAttribute('id', 'browser');
        $browserIFrame->setAttribute('frameborder', '0');
        $div->appendChild($browserIFrame);

        $separator = $dom->createElement('div');
        $separator->setAttribute('style', 'width: 3px; background-color: #AAA; cursor: ew-resize;');
        $separator->setAttribute('id', 'separator');
        $div->appendChild($separator);

        $detailIFrame = $dom->createElement('iframe');
        $detailIFrame->setAttribute('src', self::detailPage());
        $detailIFrame->setAttribute('style', 'width: 100%;');
        $detailIFrame->setAttribute('name', 'detail');
        $detailIFrame->setAttribute('id', 'detail');
        $detailIFrame->setAttribute('frameborder', '0');
        $div->appendChild($detailIFrame);

        $body->appendChild($div);

        return $body;
    }

    #[\Override]
    protected function buildHtmlHead(\DOMDocument $dom): \DOMElement
    {
        $head = parent::buildHtmlHead($dom);

        $script = $dom->createElement('script');
        $script->setAttribute('type', 'text/javascript');
        $script->setAttribute('src', 'js/main.js');
        $head->appendChild($script);

        return $head;
    }

    /**
     * The frames themselves.
     */
    #[\Override]
    protected static function belongsInTheDetailFrame(): bool
    {
        return false;
    }

    /**
     * The page the request asks for in "detail", with its query, so a page that was opened on its own can be shown
     * inside the frames. Only a page of the app beside this one, as the frame must neither load another site nor
     * the frames once more; the introduction otherwise.
     */
    private static function detailPage(): string
    {
        $page = RequestParameter::getString('detail') ?? '';

        if (preg_match('/^([a-z_-]+\.php)(?:\?.*)?\z/', $page, $matches) !== 1) {
            return self::INTRODUCTION;
        }

        $file = $matches[1];

        if ($file === 'index.php' || !is_file(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $file)) {
            return self::INTRODUCTION;
        }

        return $page;
    }
}
