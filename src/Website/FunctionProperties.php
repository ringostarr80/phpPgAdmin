<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use Locr\Lib\HTTP\StatusCode;
use PhpPgAdmin\{Config, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\Attributes;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;
use PhpPgAdmin\WebsiteComponents\SyntaxHighlighter;

/**
 * The properties of a function or procedure, with its definition.
 */
final class FunctionProperties extends Website
{
    /**
     * The number of the columns of the table of the properties, which the cells of each row share.
     */
    private const COLUMNS = 4;

    public static function buildPropertiesTable(\DOMDocument $dom, Routine $routine): \DOMElement
    {
        $attributes = $routine->Attributes;

        $rows = [
            self::buildRow($dom, 'th', 'data', [
                _('Function'),
                _('Arguments'),
                _('Returns'),
                _('Programming language'),
            ]),
            self::buildRow($dom, 'td', 'data1', [
                $routine->Signature->Name,
                $routine->Signature->Arguments,
                $routine->Returns,
                $routine->Implementation->Language,
            ]),
            ...self::buildCodeRows($dom, $routine),
            self::buildRow($dom, 'th', 'data required', [_('Function Costing')]),
            self::buildRow($dom, 'td', 'data1', [
                _('Execution Cost') . ': ' . $attributes->ExecutionCost,
                _('Result Rows') . ': ' . $attributes->ResultRows,
            ]),
            self::buildRow($dom, 'th', 'data', [_('Properties')]),
            self::buildRow($dom, 'td', 'data1', [self::buildFlags($dom, $attributes)]),
            self::buildRow($dom, 'td', 'data1', [_('Owner') . ': ' . $routine->Owner]),
        ];

        $table = $dom->createElement('table');
        $table->setAttribute('style', 'width: 90%');

        foreach ($rows as $row) {
            $table->appendChild($row);
        }

        return $table;
    }

    #[\Override]
    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $serverId = RequestParameter::getString('server') ?? '';
        $database = RequestParameter::getString('database') ?? '';
        $schema = RequestParameter::getString('schema') ?? '';

        foreach (['database' => $database, 'schema' => $schema] as $name => $value) {
            if ($value === '') {
                throw new \InvalidArgumentException(
                    "Missing required parameter: {$name}",
                    StatusCode::BadRequest->value,
                );
            }
        }

        // The name with the types of the arguments, which the trail shows, and the OID, which tells the function.
        $function = RequestParameter::getString('function') ?? '';
        $functionOid = RequestParameter::getString('function_oid') ?? '';

        $body = parent::buildHtmlBody($dom);

        $body->appendChild(WebsiteComponents::buildTopBar($dom, $database, $schema));
        $body->appendChild(WebsiteComponents::buildTrail($dom, [
            TrailSubject::Server,
            TrailSubject::Database,
            TrailSubject::Schema,
            TrailSubject::Function,
        ]));
        $body->appendChild(WebsiteComponents::buildFunctionTabs(
            dom: $dom,
            serverId: $serverId,
            database: $database,
            schema: $schema,
            function: $function,
            functionOid: $functionOid,
            activeTab: 'definition',
        ));

        // What functions.php says after altering the function.
        $message = RequestParameter::getString('message') ?? '';

        if ($message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $message));
        }

        $routine = self::routine($serverId, $database, $functionOid);

        if (is_null($routine)) {
            $p = $dom->createElement('p');
            $p->appendChild($dom->createTextNode(_('No functions found.')));
            $body->appendChild($p);

            return $body;
        }

        if ($routine->Comment !== '') {
            $pComment = $dom->createElement('p');
            $pComment->setAttribute('class', 'comment');
            $pComment->appendChild($dom->createTextNode($routine->Comment));
            $body->appendChild($pComment);
        }

        $body->appendChild(self::buildPropertiesTable($dom, $routine));

        $body->appendChild(WebsiteComponents::buildNavLinks($dom, [
            [
                'label' => _('Show all functions'),
                'url' => 'functions.php',
                'url-params' => [
                    'database' => $database,
                    'schema' => $schema,
                    'server' => $serverId,
                ],
            ],
            [
                'label' => _('Alter'),
                'url' => 'functions.php',
                'url-params' => [
                    'action' => 'edit',
                    'database' => $database,
                    'function' => $function,
                    'function_oid' => $functionOid,
                    'schema' => $schema,
                    'server' => $serverId,
                ],
            ],
            [
                'label' => _('Drop'),
                'url' => 'drop_function.php',
                'url-params' => [
                    'database' => $database,
                    'function_oid' => $functionOid,
                    'schema' => $schema,
                    'server' => $serverId,
                ],
            ],
        ]));

        return $body;
    }

    #[\Override]
    protected function title(): string
    {
        return _('Functions');
    }

    /**
     * Where the code of the function comes from: a library, PostgreSQL itself, or its definition.
     *
     * @return array{\DOMElement, \DOMElement} The row of the headings and the one of the cells.
     */
    private static function buildCodeRows(\DOMDocument $dom, Routine $routine): array
    {
        $implementation = $routine->Implementation;

        return match ($implementation->Language) {
            'c' => [
                self::buildRow($dom, 'th', 'data', [_('Object File'), _('Link Symbol')]),
                self::buildRow($dom, 'td', 'data1', [$implementation->ObjectFile, $implementation->Source]),
            ],
            'internal' => [
                self::buildRow($dom, 'th', 'data', [_('Link Symbol')]),
                self::buildRow($dom, 'td', 'data1', [$implementation->Source]),
            ],
            default => [
                self::buildRow($dom, 'th', 'data', [_('Definition')]),
                self::buildRow($dom, 'td', 'data1', [self::buildDefinition($dom, $routine)]),
            ],
        };
    }

    /**
     * The code with the numbers of its lines beside it.
     */
    private static function buildDefinition(\DOMDocument $dom, Routine $routine): \DOMElement
    {
        $code = $routine->Implementation->Source;

        $numbersPre = $dom->createElement('pre');
        $numbersPre->setAttribute('class', 'data1');
        $numbersPre->appendChild($dom->createTextNode(implode("\n", range(1, substr_count($code, "\n") + 1))));

        $codePre = SyntaxHighlighter::buildCode($dom, $code, $routine->Implementation->Language);
        $codePre->setAttribute('class', 'data1');
        // The HTML parser drops a line break right after the start tag of a pre, like after the one of a textarea (see
        // WebsiteComponents::buildTextarea()). Without this one, code that starts with a line break would lose it, and
        // its lines would no longer be beside their numbers.
        $codePre->insertBefore($dom->createTextNode("\n"), $codePre->firstChild);

        $cells = [
            [$numbersPre, 'vertical-align: top; padding-right: 10px;'],
            [$codePre, 'vertical-align: top;'],
        ];
        $tr = $dom->createElement('tr');

        foreach ($cells as [$pre, $style]) {
            $td = $dom->createElement('td');
            $td->setAttribute('class', 'data1');
            $td->setAttribute('style', $style);
            $td->appendChild($pre);
            $tr->appendChild($td);
        }

        $table = $dom->createElement('table');
        $table->appendChild($tr);

        return $table;
    }

    /**
     * The attributes of CREATE FUNCTION that say how PostgreSQL calls the function, one per line.
     */
    private static function buildFlags(\DOMDocument $dom, Attributes $attributes): \DOMDocumentFragment
    {
        $flags = [
            $attributes->Volatility->value,
            $attributes->IsStrict ? 'RETURNS NULL ON NULL INPUT' : 'CALLED ON NULL INPUT',
            $attributes->IsSecurityDefiner ? 'SECURITY DEFINER' : 'SECURITY INVOKER',
        ];

        $fragment = $dom->createDocumentFragment();

        foreach ($flags as $flag) {
            $fragment->appendChild($dom->createTextNode($flag));
            $fragment->appendChild($dom->createElement('br'));
        }

        return $fragment;
    }

    /**
     * A row of headings or of cells, which share the columns of the table.
     *
     * @param 'td'|'th' $tagName
     * @param non-empty-list<string|\DOMNode> $contents The text or the content of each cell.
     */
    private static function buildRow(\DOMDocument $dom, string $tagName, string $class, array $contents): \DOMElement
    {
        $colspan = intdiv(self::COLUMNS, count($contents));
        $tr = $dom->createElement('tr');

        foreach ($contents as $content) {
            $cell = $dom->createElement($tagName);
            $cell->setAttribute('class', $class);

            if ($colspan > 1) {
                $cell->setAttribute('colspan', (string)$colspan);
            }

            $cell->appendChild(is_string($content) ? $dom->createTextNode($content) : $content);
            $tr->appendChild($cell);
        }

        return $tr;
    }

    /**
     * The function of the request, null if there is none with its OID or no login to the server.
     */
    private static function routine(string $serverId, string $database, string $functionOid): ?Routine
    {
        $oid = filter_var($functionOid, FILTER_VALIDATE_INT);

        if ($oid === false) {
            return null;
        }

        return PhpPgAdminConnection::createFromServerSession(
            Logins::serverSession($serverId, Config::getServers()),
            $database,
        )?->getRoutine($oid);
    }
}
