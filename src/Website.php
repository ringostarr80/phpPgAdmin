<?php

declare(strict_types=1);

namespace PhpPgAdmin;

use Locr\Lib\HTTP\StatusCode;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;

abstract class Website
{
    public const APP_NAME = 'phpPgAdmin';
    public const APP_VERSION = '8.0.0-prealpha';

    protected string $message = '';
    protected ?\PDOException $pdoException = null;

    /**
     * @var array<string, array{'src': string, 'type'?: 'text/javascript'|'module'}>
     */
    protected array $scripts = [
        'jquery' => [
            'src' => 'libraries/js/jquery-3.7.1.min.js',
        ],
    ];

    public function __construct()
    {
        // The pages build their URLs with http_build_query(), and the DOM escapes them. redirect.php shows some of them
        // after libraries/lib.inc.php, which sets &amp; as the separator for the legacy pages, which write their HTML.
        ini_set('arg_separator.output', '&');

        if (!($this instanceof Website\Exception)) {
            set_exception_handler([Website\Exception::class, 'handle']);
        }

        Session::start();

        Language::setLocale(Config::locale());
        bindtextdomain('messages', dirname(__DIR__) . DIRECTORY_SEPARATOR . 'locale');

        // After the session is started, which holds the logins. Before the constructors of the pages go on, which
        // handle the posted forms.
        if (static::requiresServerLogin()) {
            self::redirectToLoginUnlessLoggedIn();
        }
    }

    public function buildHtmlDocument(): \DOMDocument
    {
        $domImpl = new \DOMImplementation();
        $doctype = $domImpl->createDocumentType('html', '', '');
        $dom = $domImpl->createDocument('', '', $doctype);
        // Without it, newer versions of libxml2 write the characters beyond ASCII as numeric references. Browsers read
        // the ones from &#128; to &#159; as Windows-1252, so a form would post other characters than its text has.
        $dom->encoding = 'UTF-8';
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;

        $root = $dom->createElement('html');
        $root->setAttribute('lang', str_replace('_', '-', Config::locale()));
        $root->appendChild($this->buildHtmlHead($dom));

        $body = $this->buildHtmlBody($dom);

        // At the end of the page, like the legacy Misc::printFooter().
        if (Session::consumeBrowserReloadRequest()) {
            $body->appendChild(WebsiteComponents::buildBrowserReloadScript($dom));
        }

        $root->appendChild($body);
        $dom->appendChild($root);

        return $dom;
    }

    public function buildHtmlString(): string
    {
        $dom = $this->buildHtmlDocument();

        return $dom->saveHTML() ?: '';
    }

    /**
     * Whether the page is only shown while one is logged in to the server of the request. Like the legacy pages, which
     * need a login unless they set $_no_db_connection (see libraries/lib.inc.php).
     */
    public static function requiresServerLogin(): bool
    {
        return true;
    }

    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $body = $dom->createElement('body');

        if (!is_null($this->pdoException)) {
            $body->appendChild($this->buildPdoExceptionMessage($dom, $this->pdoException));
        }

        return $body;
    }

    protected function buildHtmlHead(\DOMDocument $dom): \DOMElement
    {
        $head = $dom->createElement('head');

        $metaContentType = $dom->createElement('meta');
        $metaContentType->setAttribute('http-equiv', 'Content-Type');
        $metaContentType->setAttribute('content', 'text/html; charset=utf-8');
        $head->appendChild($metaContentType);

        $metaColorScheme = $dom->createElement('meta');
        $metaColorScheme->setAttribute('name', 'color-scheme');
        $metaColorScheme->setAttribute('content', 'light dark');
        //$head->appendChild($metaColorScheme);

        $pageTitle = $this->title();
        $formatTitle = $pageTitle !== ''
            ? self::APP_NAME . ' - ' . $pageTitle
            : self::APP_NAME;

        $title = $dom->createElement('title');
        $title->appendChild($dom->createTextNode($formatTitle));
        $head->appendChild($title);

        $theme = Config::theme();

        $link = $dom->createElement('link');
        $link->setAttribute('rel', 'stylesheet');
        $link->setAttribute('href', "themes/{$theme}/global.css");
        $link->setAttribute('type', 'text/css');
        $link->setAttribute('id', 'csstheme');
        $head->appendChild($link);

        $link = $dom->createElement('link');
        $link->setAttribute('rel', 'shortcut icon');
        $link->setAttribute('href', "images/themes/{$theme}/Favicon.ico");
        $link->setAttribute('type', 'image/vnd.microsoft.icon');
        $head->appendChild($link);

        $link = $dom->createElement('link');
        $link->setAttribute('rel', 'icon');
        $link->setAttribute('type', 'image/png');
        $link->setAttribute('href', "images/themes/{$theme}/Introduction.png");
        $head->appendChild($link);

        // First, so a page that was opened on its own is reloaded before the other scripts run.
        $scripts = static::belongsInTheDetailFrame()
            ? ['detailframe' => ['src' => 'js/detailframe.js'], ...$this->scripts]
            : $this->scripts;

        foreach ($scripts as $script) {
            $scriptElement = $dom->createElement('script');
            $scriptElement->setAttribute('src', $script['src']);
            $scriptElement->setAttribute('type', $script['type'] ?? 'text/javascript');
            $head->appendChild($scriptElement);
        }

        return $head;
    }

    /**
     * The title of the page, which the title of the window ends with. Asked for while the page is built, when the
     * constructor has set the locale for its translation.
     */
    protected function title(): string
    {
        return '';
    }

    protected function buildTitle(\DOMDocument $dom, string $title): \DOMElement
    {
        $h2 = $dom->createElement('h2');
        $h2->appendChild($dom->createTextNode($title));

        return $h2;
    }

    protected function buildPdoExceptionMessage(\DOMDocument $dom, \PDOException $exc): \DOMElement
    {
        $table = $dom->createElement('table');
        $table->setAttribute('class', 'error');
        $table->setAttribute('style', 'margin-bottom: 10px; width: 100%;');
        $table->setAttribute('cellpadding', '5');

        $tBody = $dom->createElement('tbody');
        $tr = $dom->createElement('tr');
        $td = $dom->createElement('td');

        $p1 = $dom->createElement('p');
        $p1->setAttribute('style', 'font-weight: bold;');
        $p1->appendChild($dom->createTextNode(_('SQL error:')));

        $sqlErrorMessage = $exc->getMessage();

        if (!is_null($exc->errorInfo)) {
            foreach ($exc->errorInfo as $errorInfoItem) {
                if (is_string($errorInfoItem) && str_starts_with($errorInfoItem, 'ERROR')) {
                    $sqlErrorMessage = $errorInfoItem;

                    break;
                }
            }
        }

        $pre = $dom->createElement('pre');
        $pre->setAttribute('class', 'error');
        $pre->appendChild($dom->createTextNode($sqlErrorMessage));

        $inStatementMessage = 'unknown';

        $excTrace = $exc->getTrace();

        foreach ($excTrace as $traceItem) {
            if (
                isset($traceItem['class']) &&
                $traceItem['class'] === 'PDO' &&
                isset($traceItem['type']) &&
                $traceItem['type'] === '->' &&
                $traceItem['function'] === 'exec' &&
                isset($traceItem['args']) &&
                isset($traceItem['args'][0]) &&
                is_string($traceItem['args'][0])
            ) {
                $inStatementMessage = $traceItem['args'][0];
            }
        }

        $p2 = $dom->createElement('p');
        $span = $dom->createElement('span');
        $span->setAttribute('style', 'font-weight: bold;');
        $span->appendChild($dom->createTextNode(_('In statement:')));
        $p2->appendChild($span);
        $p2->appendChild($dom->createElement('br'));
        $p2->appendChild($dom->createTextNode($inStatementMessage));

        $td->appendChild($p1);
        $td->appendChild($pre);
        $td->appendChild($p2);

        $tr->appendChild($td);
        $tBody->appendChild($tr);

        $table->appendChild($tBody);

        return $table;
    }

    /**
     * Whether the page is shown in the detail frame of index.php, into which it reloads itself when it was opened on
     * its own (see js/detailframe.js). Not so the frames and the browser tree, nor the pages of the windows of their
     * own.
     */
    protected static function belongsInTheDetailFrame(): bool
    {
        return true;
    }

    /**
     * Leads to the page that a posted form led to, unless the form shows this page again.
     *
     * @param ?string $url The page to lead to, or null to show this page again.
     */
    protected static function redirectTo(?string $url): void
    {
        if (!is_null($url) && !headers_sent()) {
            header('Location: ' . $url);
            die;
        }
    }

    /**
     * The legacy pages show the login form in place. Here a page leads to it, like the browser tree does (see
     * Website\Redirect): showing it in place would need a second page, which would start the session again.
     */
    private static function redirectToLoginUnlessLoggedIn(): void
    {
        $serverId = RequestParameter::getString('server') ?? '';

        if ($serverId === '') {
            throw new \InvalidArgumentException('Missing required parameter: server', StatusCode::BadRequest->value);
        }

        if (!Logins::isLoggedIn($serverId)) {
            header('Location: ' . Website\Login::buildUrl($serverId, Website\Login::buildReturnUrl()));
            exit;
        }
    }
}
