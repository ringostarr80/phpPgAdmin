<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use PhpPgAdmin\{Config, Session, Website, WebsiteComponents};
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Infrastructure\Http\{FileUpload, RequestParameter};
use PhpPgAdmin\Infrastructure\Session\Logins;

final class SqlEdit extends Website
{
    public function __construct()
    {
        parent::__construct();

        $this->scripts['sqledit'] = [
            'src' => 'js/sqledit.js',
        ];
    }

    /**
     * The filters of the Find form, as in the legacy page: the advanced object types only with show_advanced, after the
     * others.
     *
     * @param ?bool $showAdvanced Whether to offer the advanced object types; show_advanced by default.
     * @return array<string, string> The labels by the filter value, which database.php takes; '' for all objects.
     */
    public static function findFilters(?bool $showAdvanced = null): array
    {
        $filters = [
            '' => _('All objects'),
            'COLUMN' => _('Columns'),
            'CONSTRAINT' => _('Constraints'),
            'DOMAIN' => _('Domains'),
            'FUNCTION' => _('Functions'),
            'INDEX' => _('Indexes'),
            'RULE' => _('Rules'),
            'SCHEMA' => _('Schemas'),
            'SEQUENCE' => _('Sequences'),
            'TABLE' => _('Tables'),
            'TRIGGER' => _('Triggers'),
            'VIEW' => _('Views'),
        ];

        if ($showAdvanced ?? Config::showAdvanced()) {
            $filters += [
                'AGGREGATE' => _('Aggregates'),
                'CONVERSION' => _('Conversions'),
                'LANGUAGE' => _('Languages'),
                'OPCLASS' => _('Op Classes'),
                'OPERATOR' => _('Operators'),
                'TYPE' => _('Types'),
            ];
        }

        return $filters;
    }

    #[\Override]
    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $body = parent::buildHtmlBody($dom);

        $serverId = RequestParameter::getString('server') ?? '';
        // Like the legacy page, it shows the SQL form for any action other than find.
        $actionParam = RequestParameter::getString('action') === 'find'
            ? 'find'
            : 'sql';

        $body->appendChild(WebsiteComponents::buildSqlWindowTabs(
            dom: $dom,
            serverId: $serverId,
            activeTab: $actionParam,
            database: RequestParameter::getString('database'),
            schema: RequestParameter::getString('schema'),
        ));

        $databaseParam = RequestParameter::getString('database');
        $formPage = match ($actionParam) {
            'find' => 'database.php',
            'sql' => 'sql.php',
        };

        $form = $dom->createElement('form');
        // The database is in the URL, which has all characters of its name. An attribute can lose some of them, and
        // browsers post a line break as CRLF. On submit, js/sqledit.js puts the one of the select there.
        $form->setAttribute('action', $formPage . '?' . http_build_query(['database' => $databaseParam ?? '']));
        $form->setAttribute('method', 'post');
        $form->setAttribute('enctype', 'multipart/form-data');
        $form->setAttribute('target', 'detail');

        $table = $dom->createElement('table');
        $table->setAttribute('style', 'width: 100%;');
        $tBody = $dom->createElement('tbody');

        $tr = $dom->createElement('tr');

        $tdServerSelection = $dom->createElement('td');
        $labelForServer = $dom->createElement('label');
        $labelForServer->setAttribute('for', 'server');
        $labelForServer->appendChild($dom->createTextNode(_('Server')));
        $helpLink = WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => 'pg.server',
                'server' => $serverId,
            ],
        );
        $labelForServer->appendChild($helpLink);
        $tdServerSelection->appendChild($labelForServer);
        $tdServerSelection->appendChild($dom->createTextNode(': '));
        $serverSelection = $dom->createElement('select');
        $serverSelection->setAttribute('name', 'server');
        $serverSelection->setAttribute('id', 'server');
        $serverSelection->setAttribute('onchange', 'changeServer(event)');
        // Like the legacy page, it offers only the servers with a login; any other one would lead to the login form.
        $servers = Logins::loggedInServers(Config::getServers());

        foreach ($servers as $server) {
            $option = $dom->createElement('option');
            $option->setAttribute('value', $server->id());

            if ($server->id() === $serverId) {
                $option->setAttribute('selected', 'selected');
            }

            $option->appendChild($dom->createTextNode($server->Name . ' (' . $server->id() . ')'));
            $serverSelection->appendChild($option);
        }

        $tdServerSelection->appendChild($serverSelection);

        $tdDatabaseSelection = $dom->createElement('td');
        $tdDatabaseSelection->setAttribute('style', 'text-align: right;');
        $labelForDatabase = $dom->createElement('label');
        $labelForDatabase->setAttribute('for', 'database');
        $labelForDatabase->appendChild($dom->createTextNode(_('Database')));
        $helpLink = WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => 'pg.database',
                'server' => $serverId,
            ],
        );
        $labelForDatabase->appendChild($helpLink);
        $labelForDatabase->appendChild($dom->createTextNode(': '));
        $tdDatabaseSelection->appendChild($labelForDatabase);
        $databaseSelection = $dom->createElement('select');
        $databaseSelection->setAttribute('id', 'database');
        $databaseSelection->setAttribute('onchange', 'changeServer(event)');
        // Only js/sqledit.js makes a choice take effect, so it enables the select. Without the script, the SQL runs in
        // the database that the select shows.
        $databaseSelection->setAttribute('disabled', 'disabled');
        $emptyOption = $dom->createElement('option', '--');
        $emptyOption->setAttribute('value', '');
        $databaseSelection->appendChild($emptyOption);
        $serverSession = Logins::serverSession($serverId, Config::getServers());
        // Like the legacy page, it connects to the chosen database, whose search path the SQL form starts with.
        // Every database lists the same databases.
        $db = PhpPgAdminConnection::createFromServerSession(
            $serverSession,
            $databaseParam === '' ? null : $databaseParam,
        );

        if (!is_null($db)) {
            $dbs = $db->getDatabases();

            foreach ($dbs as $dbMetaData) {
                $option = $dom->createElement('option');
                // Encoded, as an attribute can lose characters of the name.
                $option->setAttribute('value', rawurlencode($dbMetaData['datname']));

                if ($dbMetaData['datname'] === $databaseParam) {
                    $option->setAttribute('selected', 'selected');
                }

                $option->appendChild($dom->createTextNode($dbMetaData['datname']));
                $databaseSelection->appendChild($option);
            }
        }

        $tdDatabaseSelection->appendChild($databaseSelection);

        $tr->appendChild($tdServerSelection);
        $tr->appendChild($tdDatabaseSelection);

        $tBody->appendChild($tr);
        $table->appendChild($tBody);

        $form->appendChild($table);

        match ($actionParam) {
            'find' => $this->appendFindPart($form),
            'sql' => $this->appendSqlPart($form, $serverId, $db),
        };

        $body->appendChild($form);

        return $body;
    }

    #[\Override]
    protected function title(): string
    {
        return match (RequestParameter::getString('action')) {
            'find' => _('Find'),
            default => _('SQL'),
        };
    }

    /**
     * The SQL window, which the top bar opens as a window of its own.
     */
    #[\Override]
    protected static function belongsInTheDetailFrame(): bool
    {
        return false;
    }

    private function appendFindPart(\DOMElement $element): void
    {
        $dom = $element->ownerDocument;

        if (is_null($dom)) {
            throw new \RuntimeException('DOMDocument is not set for the element.');
        }

        $pFind = $dom->createElement('p');

        $inputTerm = $dom->createElement('input');
        $inputTerm->setAttribute('name', 'term');
        $inputTerm->setAttribute('id', 'term');
        $inputTerm->setAttribute('value', RequestParameter::getString('term') ?? '');
        $inputTerm->setAttribute('size', '32');
        $inputTerm->setAttribute('maxlength', '63');
        // Like the legacy page, it puts the cursor in the term, so one can type it right away.
        $inputTerm->setAttribute('autofocus', 'autofocus');

        $filterSelection = $dom->createElement('select');
        $filterSelection->setAttribute('name', 'filter');
        $filterSelection->setAttribute('id', 'filter');

        $filterParam = RequestParameter::getString('filter') ?? '';

        foreach (self::findFilters() as $key => $value) {
            $option = $dom->createElement('option');
            $option->setAttribute('value', $key);

            if ($key === $filterParam) {
                $option->setAttribute('selected', 'selected');
            }

            $option->appendChild($dom->createTextNode($value));
            $filterSelection->appendChild($option);
        }

        $inputSubmit = $dom->createElement('input');
        $inputSubmit->setAttribute('type', 'submit');
        $inputSubmit->setAttribute('value', _('Find'));

        $inputAction = $dom->createElement('input');
        $inputAction->setAttribute('type', 'hidden');
        $inputAction->setAttribute('name', 'action');
        $inputAction->setAttribute('value', 'find');
        $pFind->appendChild($inputAction);

        $pFind->appendChild($inputTerm);
        $pFind->appendChild($dom->createTextNode(' '));
        $pFind->appendChild($filterSelection);
        $pFind->appendChild($dom->createTextNode(' '));
        $pFind->appendChild($inputSubmit);
        $pFind->appendChild($inputAction);

        $element->appendChild($pFind);
    }

    private function appendSqlPart(\DOMElement $element, string $serverId, ?PhpPgAdminConnection $db): void
    {
        $dom = $element->ownerDocument;

        if (is_null($dom)) {
            throw new \RuntimeException('DOMDocument is not set for the element.');
        }

        $pSchemaSearchPath = $dom->createElement('p');
        $labelForSearchPath = $dom->createElement('label');
        $labelForSearchPath->setAttribute('for', 'search_path');
        $labelForSearchPath->appendChild($dom->createTextNode(_('Schema search path')));
        $pSchemaSearchPath->appendChild($labelForSearchPath);
        $searchPathHelp = WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => 'pg.schema.search_path',
                'server' => $serverId,
            ],
        );
        $pSchemaSearchPath->appendChild($searchPathHelp);
        $pSchemaSearchPath->appendChild($dom->createTextNode(': '));
        $inputSearchPath = $dom->createElement('input');
        $inputSearchPath->setAttribute('type', 'text');
        $inputSearchPath->setAttribute('name', 'search_path');
        $inputSearchPath->setAttribute('id', 'search_path');
        $inputSearchPath->setAttribute('size', '50');
        $searchPathParam = RequestParameter::getString('search_path') ?? self::searchPathOf($db);
        $inputSearchPath->setAttribute('value', $searchPathParam);
        $pSchemaSearchPath->appendChild($inputSearchPath);

        // Like the legacy page, it starts with the query executed last. Unlike the legacy page, it keeps the entered
        // query, even an empty one, when js/sqledit.js opens it again for another server or database.
        $queryParam = RequestParameter::getString('query') ?? Session::lastSqlQuery();
        $textareaQuery = WebsiteComponents::buildTextarea($dom, $queryParam);
        $textareaQuery->setAttribute('style', 'width: 98%;');
        $textareaQuery->setAttribute('rows', '10');
        $textareaQuery->setAttribute('cols', '50');
        $textareaQuery->setAttribute('name', 'query');
        $textareaQuery->setAttribute('id', 'query');
        // Like the legacy page, it puts the cursor in the query, so one can type it right away.
        $textareaQuery->setAttribute('autofocus', 'autofocus');

        $pPaginate = $dom->createElement('p');
        $inputPaginate = $dom->createElement('input');
        $inputPaginate->setAttribute('type', 'checkbox');
        $inputPaginate->setAttribute('id', 'paginate');
        $inputPaginate->setAttribute('name', 'paginate');

        if (RequestParameter::getString('paginate') !== null) {
            $inputPaginate->setAttribute('checked', 'checked');
        }

        $labelForPaginate = $dom->createElement('label');
        $labelForPaginate->setAttribute('for', 'paginate');
        $labelForPaginate->appendChild($dom->createTextNode(_('Paginate results')));
        $pPaginate->appendChild($inputPaginate);
        $pPaginate->appendChild($dom->createTextNode(' '));
        $pPaginate->appendChild($labelForPaginate);

        $pButtons = $dom->createElement('p');
        $inputExecute = $dom->createElement('input');
        $inputExecute->setAttribute('type', 'submit');
        $inputExecute->setAttribute('name', 'execute');
        $inputExecute->setAttribute('accesskey', 'r');
        $inputExecute->setAttribute('value', _('Execute'));
        $inputReset = $dom->createElement('input');
        $inputReset->setAttribute('type', 'reset');
        $inputReset->setAttribute('accesskey', 'q');
        $inputReset->setAttribute('value', _('Reset'));
        $pButtons->appendChild($inputExecute);
        $pButtons->appendChild($dom->createTextNode(' '));
        $pButtons->appendChild($inputReset);

        $element->appendChild($pSchemaSearchPath);
        $element->appendChild($textareaQuery);

        // Like the legacy page, it offers the upload only if PHP accepts one, and only up to the size PHP accepts.
        $maxUploadSize = FileUpload::maxSize();

        if ($maxUploadSize !== null) {
            $element->appendChild(self::buildUploadPart($dom, $maxUploadSize));
        }

        $element->appendChild($pPaginate);
        $element->appendChild($pButtons);
    }

    /**
     * The upload of an SQL script, which PHP rejects if it is larger than $maxSize bytes (0 for any size).
     */
    private static function buildUploadPart(\DOMDocument $dom, int $maxSize): \DOMElement
    {
        $pUpload = $dom->createElement('p');
        $inputMaxFileSize = $dom->createElement('input');
        $inputMaxFileSize->setAttribute('type', 'hidden');
        $inputMaxFileSize->setAttribute('name', 'MAX_FILE_SIZE');
        $inputMaxFileSize->setAttribute('value', (string)$maxSize);
        $labelForScript = $dom->createElement('label');
        $labelForScript->setAttribute('for', 'script');
        $labelForScript->appendChild($dom->createTextNode(_('or upload an SQL script:')));
        $labelForScript->appendChild($dom->createTextNode(' '));
        $inputScript = $dom->createElement('input');
        $inputScript->setAttribute('id', 'script');
        $inputScript->setAttribute('name', 'script');
        $inputScript->setAttribute('type', 'file');
        $pUpload->appendChild($inputMaxFileSize);
        $pUpload->appendChild($labelForScript);
        $pUpload->appendChild($inputScript);

        return $pUpload;
    }

    /**
     * The search path the SQL form starts with, like in the legacy page: the one of the connection, with the schema
     * the window was opened from in front of it.
     */
    private static function searchPathOf(?PhpPgAdminConnection $db): string
    {
        $searchPath = $db?->getSearchPath() ?? [];
        $schema = RequestParameter::getString('schema') ?? '';

        if ($schema !== '') {
            // PostgreSQL searches a schema only at its first place, so the legacy page showed it only once.
            $searchPath = array_unique([$schema, ...$searchPath]);
        }

        return implode(',', $searchPath);
    }
}
