<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use Locr\Lib\HTTP\StatusCode;
use PhpPgAdmin\{Config, Session, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;

/**
 * The functions and procedures of a schema.
 */
final class Functions extends Website
{
    public function __construct()
    {
        $this->scripts['multiactionform'] = ['src' => 'multiactionform.js'];

        parent::__construct();
    }

    /**
     * The table of the functions in the form of the actions on multiple lines, or a note that the schema has none.
     *
     * @param list<Routine> $routines
     * @param string $schema The schema of the page, which the form passes on.
     */
    public static function buildFunctionList(
        \DOMDocument $dom,
        array $routines,
        string $serverId,
        string $database,
        string $schema,
    ): \DOMElement {
        if (empty($routines)) {
            $p = $dom->createElement('p');
            $p->appendChild($dom->createTextNode(_('No functions found.')));

            return $p;
        }

        $form = $dom->createElement('form');
        $form->setAttribute('id', 'multi_form');
        // Posts the checked functions right to the page that asks whether to drop them. A redirect would hold them in
        // its URL, which web servers refuse if it gets too long.
        $form->setAttribute('action', 'drop_function.php');
        $form->setAttribute('method', 'post');
        $form->setAttribute('enctype', 'multipart/form-data');
        $form->appendChild(self::buildFunctionsTable($dom, $routines, $serverId, $database));
        $form->appendChild($dom->createElement('br'));
        $form->appendChild(self::buildMultipleActionsTable($dom, [
            'database' => $database,
            'schema' => $schema,
            'server' => $serverId,
        ]));

        return $form;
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

        $body = parent::buildHtmlBody($dom);

        $body->appendChild(WebsiteComponents::buildTopBar($dom, $database, $schema));
        $body->appendChild(
            WebsiteComponents::buildTrail($dom, [TrailSubject::Server, TrailSubject::Database, TrailSubject::Schema]),
        );
        $body->appendChild(WebsiteComponents::buildSchemaTabs($dom, $serverId, $database, $schema, 'functions'));

        // What drop_function.php says about the drop, or functions.php after creating a function.
        $message = Session::consumeMessage();

        if ($message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $message));
        }

        $serverSession = Logins::serverSession($serverId, Config::getServers());
        $routines = PhpPgAdminConnection::createFromServerSession($serverSession, $database)?->getRoutines($schema)
            ?? [];

        $body->appendChild(self::buildFunctionList($dom, $routines, $serverId, $database, $schema));

        $createUrlParams = [
            'action' => 'create',
            'database' => $database,
            'schema' => $schema,
            'server' => $serverId,
        ];
        $body->appendChild(WebsiteComponents::buildNavLinks($dom, [
            [
                'label' => _('Create SQL/PL function'),
                'url' => 'functions.php',
                'url-params' => $createUrlParams,
            ],
            [
                'label' => _('Create internal function'),
                'url' => 'functions.php',
                'url-params' => [...$createUrlParams, 'language' => 'internal'],
            ],
            [
                'label' => _('Create C function'),
                'url' => 'functions.php',
                'url-params' => [...$createUrlParams, 'language' => 'C'],
            ],
            [
                'label' => _('Create procedure'),
                'url' => 'functions.php',
                'url-params' => [...$createUrlParams, 'kind' => 'procedure'],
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
     * @param int $index The position of the row in the table, from 0.
     */
    private static function buildFunctionRow(
        \DOMDocument $dom,
        Routine $routine,
        int $index,
        string $serverId,
        string $database,
    ): \DOMElement {
        // The themes style opbutton1 in the rows with data1 and opbutton2 in those with data2.
        $rowNumber = $index % 2 + 1;

        $tr = $dom->createElement('tr');
        $tr->setAttribute('class', "data{$rowNumber}");

        $inputCheckbox = $dom->createElement('input');
        $inputCheckbox->setAttribute('type', 'checkbox');
        $inputCheckbox->setAttribute('name', 'function_oid[]');
        $inputCheckbox->setAttribute('value', (string)$routine->Oid);
        $tdCheckbox = $dom->createElement('td');
        $tdCheckbox->appendChild($inputCheckbox);
        $tr->appendChild($tdCheckbox);

        $signature = (string)$routine->Signature;
        $functionUrlParams = [
            'database' => $database,
            'function' => $signature,
            'function_oid' => $routine->Oid,
            'schema' => $routine->Signature->Schema,
            'server' => $serverId,
        ];

        $tr->appendChild(self::buildLinkCell($dom, $signature, 'redirect.php', [
            'action' => 'properties',
            ...$functionUrlParams,
            'subject' => 'function',
        ]));

        foreach ([$routine->Returns, $routine->Owner, $routine->Implementation->Language] as $text) {
            $td = $dom->createElement('td');
            $td->appendChild($dom->createTextNode($text));
            $tr->appendChild($td);
        }

        $actions = [
            [_('Alter'), 'functions.php', ['action' => 'edit', ...$functionUrlParams]],
            [
                _('Drop'),
                'drop_function.php',
                [
                    'database' => $database,
                    'function_oid' => $routine->Oid,
                    'schema' => $routine->Signature->Schema,
                    'server' => $serverId,
                ],
            ],
            [_('Privileges'), 'privileges.php', [...$functionUrlParams, 'subject' => 'function']],
        ];

        foreach ($actions as [$text, $url, $urlParams]) {
            $td = self::buildLinkCell($dom, $text, $url, $urlParams);
            $td->setAttribute('class', "opbutton{$rowNumber}");
            $tr->appendChild($td);
        }

        // The class of the legacy Misc::printTable(), which some themes style.
        $tdComment = $dom->createElement('td');
        $tdComment->setAttribute('class', 'comment_cell');
        $tdComment->appendChild($dom->createTextNode($routine->Comment));
        $tr->appendChild($tdComment);

        return $tr;
    }

    /**
     * @param non-empty-list<Routine> $routines
     */
    private static function buildFunctionsTable(
        \DOMDocument $dom,
        array $routines,
        string $serverId,
        string $database,
    ): \DOMElement {
        $table = $dom->createElement('table');

        $tHead = $dom->createElement('thead');
        $tHeadRow = $dom->createElement('tr');
        // Above the checkboxes.
        $tHeadRow->appendChild($dom->createElement('th'));

        // The titles with the number of columns that they span, if more than one: Actions spans the ones of Alter,
        // Drop and Privileges.
        $titles = [
            [_('Function'), null],
            [_('Returns'), null],
            [_('Owner'), null],
            [_('Programming language'), null],
            [_('Actions'), 3],
            [_('Comment'), null],
        ];

        foreach ($titles as [$title, $colspan]) {
            $th = $dom->createElement('th');
            $th->setAttribute('class', 'data');

            if ($colspan !== null) {
                $th->setAttribute('colspan', (string)$colspan);
            }

            $th->appendChild($dom->createTextNode($title));
            $tHeadRow->appendChild($th);
        }

        $tHead->appendChild($tHeadRow);
        $table->appendChild($tHead);

        $tBody = $dom->createElement('tbody');

        foreach ($routines as $index => $routine) {
            $tBody->appendChild(self::buildFunctionRow($dom, $routine, $index, $serverId, $database));
        }

        $table->appendChild($tBody);

        return $table;
    }

    /**
     * A cell with a link, as the rows of the table have them for the function and its actions.
     *
     * @param array<string, int|string> $urlParams
     */
    private static function buildLinkCell(\DOMDocument $dom, string $text, string $url, array $urlParams): \DOMElement
    {
        $a = $dom->createElement('a');
        $a->setAttribute('href', $url . '?' . http_build_query($urlParams));
        $a->appendChild($dom->createTextNode($text));

        $td = $dom->createElement('td');
        $td->appendChild($a);

        return $td;
    }

    /**
     * Like the legacy Misc::printTable(), with Drop as the only action.
     *
     * @param array<string, string> $hiddenFields The parameters of the page, which the form passes on.
     */
    private static function buildMultipleActionsTable(\DOMDocument $dom, array $hiddenFields): \DOMElement
    {
        $table = $dom->createElement('table');

        $th = $dom->createElement('th');
        $th->setAttribute('class', 'data');
        $th->setAttribute('style', 'text-align: left');
        $th->setAttribute('colspan', '3');
        $th->appendChild($dom->createTextNode(_('Actions on multiple lines')));
        $trHead = $dom->createElement('tr');
        $trHead->appendChild($th);
        $tHead = $dom->createElement('thead');
        $tHead->appendChild($trHead);
        $table->appendChild($tHead);

        $tdCheckAll = $dom->createElement('td');

        foreach ([[_('Select all'), 'true'], [_('Unselect all'), 'false']] as $position => [$text, $checked]) {
            if ($position > 0) {
                $tdCheckAll->appendChild($dom->createTextNode(' / '));
            }

            $a = $dom->createElement('a');
            $a->setAttribute('href', '#');
            $a->setAttribute('onclick', "javascript:checkAll({$checked});");
            $a->appendChild($dom->createTextNode($text));
            $tdCheckAll->appendChild($a);
        }

        $tdArrow = $dom->createElement('td');
        $tdArrow->appendChild($dom->createTextNode("\u{a0}--->\u{a0}"));

        $select = $dom->createElement('select');
        $select->setAttribute('name', 'action');

        foreach (['' => '--', 'confirm_drop' => _('Drop')] as $value => $text) {
            $option = $dom->createElement('option');
            $option->setAttribute('value', (string)$value);
            $option->appendChild($dom->createTextNode($text));
            $select->appendChild($option);
        }

        $inputSubmit = $dom->createElement('input');
        $inputSubmit->setAttribute('type', 'submit');
        $inputSubmit->setAttribute('value', _('Execute'));

        $tdAction = $dom->createElement('td');
        $tdAction->appendChild($select);
        $tdAction->appendChild($inputSubmit);

        foreach ($hiddenFields as $name => $value) {
            $inputHidden = $dom->createElement('input');
            $inputHidden->setAttribute('type', 'hidden');
            $inputHidden->setAttribute('name', $name);
            $inputHidden->setAttribute('value', $value);
            $tdAction->appendChild($inputHidden);
        }

        $tr = $dom->createElement('tr');
        $tr->setAttribute('class', 'row1');
        $tr->appendChild($tdCheckAll);
        $tr->appendChild($tdArrow);
        $tr->appendChild($tdAction);
        $tBody = $dom->createElement('tbody');
        $tBody->appendChild($tr);
        $table->appendChild($tBody);

        return $table;
    }
}
