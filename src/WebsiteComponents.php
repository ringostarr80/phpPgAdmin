<?php

declare(strict_types=1);

namespace PhpPgAdmin;

use PhpPgAdmin\Application\DTO\ServerSession as DTOServerSession;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\Entities\ServerSession;
use PhpPgAdmin\DDD\ValueObjects\DbSize;
use PhpPgAdmin\Enums\SchemaSection;
use PhpPgAdmin\Infrastructure\Session\{LastTabs, Logins};
use PhpPgAdmin\WebsiteComponents\TrailBuilder;

abstract class WebsiteComponents
{
    public static function buildBackToTopLink(\DOMDocument $dom): \DOMElement
    {
        $a = $dom->createElement('a', _('back to top'));
        $a->setAttribute('href', '#');
        $a->setAttribute('class', 'bottom_link');

        return $a;
    }

    /**
     * Reloads the browser tree, like the legacy Misc::printReload(false).
     */
    public static function buildBrowserReloadScript(\DOMDocument $dom): \DOMElement
    {
        $script = $dom->createElement('script');
        $script->setAttribute('type', 'text/javascript');
        $script->appendChild($dom->createCDATASection('parent.frames.browser.location.reload();'));

        return $script;
    }

    /**
     * The tabs of the pages about one database, as in the legacy Misc::getNavTabs('database').
     *
     * @param string $activeTab 'schemas'|'sql'|'find'|'variables'|'processes'|'locks'|'admin'|'privileges'|
     *                          'languages'|'casts'|'export'
     * @param ?bool $showAdvanced Whether to show the Languages and Casts tabs; show_advanced by default.
     */
    public static function buildDatabaseTabs(
        \DOMDocument $dom,
        string $serverId,
        string $database,
        string $activeTab,
        ?bool $showAdvanced = null,
    ): \DOMElement {
        // redirect.php?subject=database opens the tab that was used last.
        LastTabs::remember('database', $activeTab);

        $urlParams = [
            'database' => $database,
            'server' => $serverId,
            'subject' => 'database',
        ];
        // Id, label, icon, URL, help page and additional URL parameters.
        $tabs = [
            ['schemas', _('Schemas'), 'Schemas', 'schemas.php', 'pg.schema', []],
            ['sql', _('SQL'), 'SqlEditor', 'database.php', 'pg.sql', ['action' => 'sql', 'new' => '1']],
            ['find', _('Find'), 'Search', 'database.php', null, ['action' => 'find']],
            ['variables', _('Variables'), 'Variables', 'database.php', 'pg.variable', ['action' => 'variables']],
            ['processes', _('Processes'), 'Processes', 'database.php', 'pg.process', ['action' => 'processes']],
            ['locks', _('Locks'), 'Key', 'database.php', 'pg.locks', ['action' => 'locks']],
            ['admin', _('Admin'), 'Admin', 'database.php', null, ['action' => 'admin']],
            ['privileges', _('Privileges'), 'Privileges', 'privileges.php', 'pg.privilege', []],
        ];

        if ($showAdvanced ?? Config::showAdvanced()) {
            $tabs[] = ['languages', _('Languages'), 'Languages', 'languages.php', 'pg.language', []];
            $tabs[] = ['casts', _('Casts'), 'Casts', 'casts.php', 'pg.cast', []];
        }

        $tabs[] = ['export', _('Export'), 'Export', 'database.php', null, ['action' => 'export']];

        return self::buildObjectTabs($dom, $serverId, $tabs, $activeTab, $urlParams);
    }

    public static function buildDatabasesTable(\DOMDocument $dom, ?ServerSession $serverSession): \DOMElement
    {
        $dbConnection = PhpPgAdminConnection::createFromServerSession($serverSession);

        $table = $dom->createElement('table');
        $table->setAttribute('style', 'width: 100%;');

        $tHead = $dom->createElement('thead');
        $trHead = $dom->createElement('tr');
        $thEmpty = $dom->createElement('th');
        $thDatabase = $dom->createElement('th', _('Database'));
        $thDatabase->setAttribute('class', 'data');
        $thOwner = $dom->createElement('th', _('Owner'));
        $thOwner->setAttribute('class', 'data');
        $thEncoding = $dom->createElement('th', _('Encoding'));
        $thEncoding->setAttribute('class', 'data');
        $thCollation = $dom->createElement('th', _('Collation'));
        $thCollation->setAttribute('class', 'data');
        $thCharacterType = $dom->createElement('th', _('Character Type'));
        $thCharacterType->setAttribute('class', 'data');
        $thTablespace = $dom->createElement('th', _('Tablespace'));
        $thTablespace->setAttribute('class', 'data');
        $thSize = $dom->createElement('th', _('Size'));
        $thSize->setAttribute('class', 'data');
        $thActions = $dom->createElement('th', _('Actions'));
        $thActions->setAttribute('class', 'data');
        $thActions->setAttribute('colspan', '3');
        $thComment = $dom->createElement('th', _('Comment'));
        $thComment->setAttribute('class', 'data');
        $trHead->appendChild($thEmpty);
        $trHead->appendChild($thDatabase);
        $trHead->appendChild($thOwner);
        $trHead->appendChild($thEncoding);
        $trHead->appendChild($thCollation);
        $trHead->appendChild($thCharacterType);
        $trHead->appendChild($thTablespace);
        $trHead->appendChild($thSize);
        $trHead->appendChild($thActions);
        $trHead->appendChild($thComment);
        $tHead->appendChild($trHead);

        $tBody = $dom->createElement('tbody');

        $dbs = $dbConnection?->getDatabases();

        if (is_iterable($dbs)) {
            $dbCounter = 0;

            foreach ($dbs as $db) {
                $dbCounter++;
                // The themes style opbutton1 in the rows with data1 and opbutton2 in those with data2.
                $rowNumber = $dbCounter % 2 !== 0
                    ? '1'
                    : '2';

                $tr = $dom->createElement('tr');
                $tr->setAttribute('class', 'data' . $rowNumber);

                $tdCheckbox = $dom->createElement('td');
                $inputCheckbox = $dom->createElement('input');
                $inputCheckbox->setAttribute('type', 'checkbox');
                $inputCheckbox->setAttribute('name', 'ma[]');

                $dbName = $db['datname'];
                // Encoded, as an attribute can lose characters of the name.
                $inputCheckbox->setAttribute('value', rawurlencode($dbName));
                $tdCheckbox->appendChild($inputCheckbox);

                $tdDatabase = $dom->createElement('td');
                $aDatabase = $dom->createElement('a');
                $aDatabase->appendChild($dom->createTextNode($dbName));
                $dbUrl = 'redirect.php';
                $dbUrlParams = [
                    'database' => $dbName,
                    'server' => $serverSession?->id() ?? '',
                    'subject' => 'database',
                ];
                $aDatabase->setAttribute('href', $dbUrl . '?' . http_build_query($dbUrlParams));
                $tdDatabase->appendChild($aDatabase);

                $tdOwner = $dom->createElement('td');
                $tdOwner->appendChild($dom->createTextNode($db['datowner']));
                $tdEncoding = $dom->createElement('td');
                $tdEncoding->appendChild($dom->createTextNode($db['datencoding']));
                $tdCollation = $dom->createElement('td');
                $tdCollation->appendChild($dom->createTextNode($db['datcollate']));
                $tdCharacterType = $dom->createElement('td');
                $tdCharacterType->appendChild($dom->createTextNode($db['datctype']));
                $tdTablespace = $dom->createElement('td');
                $tdTablespace->appendChild($dom->createTextNode($db['tablespace']));
                // getDatabases() gives -1 as the size of a database the user may not connect to.
                $tdSize = $dom->createElement(
                    'td',
                    $db['dbsize'] === -1 ? _('No Access') : (new DbSize($db['dbsize']))->prettyFormat(),
                );

                $tdActionDelete = $dom->createElement('td');
                $tdActionDelete->setAttribute('class', 'opbutton' . $rowNumber);
                $aDelete = $dom->createElement('a');
                $deleteUrl = 'drop_db.php';
                $deleteUrlParams = [
                    'database' => $dbName,
                    'server' => $serverSession?->id() ?? '',
                ];
                $aDelete->setAttribute('href', $deleteUrl . '?' . http_build_query($deleteUrlParams));
                $aDelete->appendChild($dom->createTextNode(_('Delete')));
                $tdActionDelete->appendChild($aDelete);

                $tdActionPrivileges = $dom->createElement('td');
                $tdActionPrivileges->setAttribute('class', 'opbutton' . $rowNumber);
                $aPrivileges = $dom->createElement('a');
                $privilegesUrl = 'privileges.php';
                $privilegesUrlParams = [
                    'database' => $dbName,
                    'server' => $serverSession?->id() ?? '',
                    'subject' => 'database',
                ];
                $aPrivileges->setAttribute('href', $privilegesUrl . '?' . http_build_query($privilegesUrlParams));
                $aPrivileges->appendChild($dom->createTextNode(_('Privileges')));
                $tdActionPrivileges->appendChild($aPrivileges);

                $tdActionAlter = $dom->createElement('td');
                $tdActionAlter->setAttribute('class', 'opbutton' . $rowNumber);
                $aAlter = $dom->createElement('a');
                $alterUrl = 'alter_db.php';
                $alterUrlParams = [
                    'database' => $dbName,
                    'server' => $serverSession?->id() ?? '',
                ];
                $aAlter->setAttribute('href', $alterUrl . '?' . http_build_query($alterUrlParams));
                $aAlter->appendChild($dom->createTextNode(_('Alter')));
                $tdActionAlter->appendChild($aAlter);

                $tdComment = $dom->createElement('td');
                $tdComment->appendChild($dom->createTextNode($db['datcomment']));

                $tr->appendChild($tdCheckbox);
                $tr->appendChild($tdDatabase);
                $tr->appendChild($tdOwner);
                $tr->appendChild($tdEncoding);
                $tr->appendChild($tdCollation);
                $tr->appendChild($tdCharacterType);
                $tr->appendChild($tdTablespace);
                $tr->appendChild($tdSize);
                $tr->appendChild($tdActionDelete);
                $tr->appendChild($tdActionPrivileges);
                $tr->appendChild($tdActionAlter);
                $tr->appendChild($tdComment);

                $tBody->appendChild($tr);
            }
        }

        $table->appendChild($tHead);
        $table->appendChild($tBody);

        return $table;
    }

    /**
     * The tabs of the pages about one function, as in the legacy Misc::getNavTabs('function').
     *
     * @param string $function The name of the function with the types of its arguments, which the trail shows.
     * @param string $activeTab 'definition'|'privileges'
     */
    public static function buildFunctionTabs(
        \DOMDocument $dom,
        string $serverId,
        string $database,
        string $schema,
        string $function,
        string $functionOid,
        string $activeTab,
    ): \DOMElement {
        // redirect.php?subject=function opens the tab that was used last.
        LastTabs::remember('function', $activeTab);

        $urlParams = [
            'database' => $database,
            'function' => $function,
            'function_oid' => $functionOid,
            'schema' => $schema,
            'server' => $serverId,
            'subject' => 'function',
        ];
        // Id, label, icon, URL, help page and additional URL parameters.
        $tabs = [
            ['definition', _('Definition'), 'Definition', 'functions.php', null, ['action' => 'properties']],
            ['privileges', _('Privileges'), 'Privileges', 'privileges.php', null, []],
        ];

        return self::buildObjectTabs($dom, $serverId, $tabs, $activeTab, $urlParams);
    }

    /**
     * @param array<string, string|int|float> $urlParams
     */
    public static function buildHelpLink(\DOMDocument $dom, string $url, ?array $urlParams = null): \DOMElement
    {
        $a = $dom->createElement('a', '?');
        $href = $url;

        if (!is_null($urlParams)) {
            $href .= '?' . http_build_query($urlParams);
        }

        $a->setAttribute('href', $href);
        $a->setAttribute('class', 'help');
        $a->setAttribute('title', _('Help'));
        $a->setAttribute('target', 'phppgadminhelp');

        return $a;
    }

    public static function buildMessage(\DOMDocument $dom, string $message): \DOMElement
    {
        $pMessage = $dom->createElement('p');
        $pMessage->setAttribute('class', 'message');

        // Each line on a line of its own, like the legacy messages, which separated their lines by <br />.
        foreach (explode("\n", $message) as $index => $line) {
            if ($index > 0) {
                $pMessage->appendChild($dom->createElement('br'));
            }

            $pMessage->appendChild($dom->createTextNode($line));
        }

        return $pMessage;
    }

    public static function buildMultipleActionsTableForDatabases(
        \DOMDocument $dom,
        ?ServerSession $serverSession,
    ): \DOMElement {
        $table = $dom->createElement('table');

        $tHead = $dom->createElement('thead');
        $trHead = $dom->createElement('tr');
        $tHead->appendChild($trHead);
        $thAction = $dom->createElement('th');
        $thAction->setAttribute('class', 'data');
        $thAction->setAttribute('colspan', '3');
        $thAction->appendChild($dom->createTextNode(_('Actions on multiple lines')));
        $tHead->appendChild($thAction);

        $tBody = $dom->createElement('tbody');
        $trRow1 = $dom->createElement('tr');
        $trRow1->setAttribute('class', 'row1');

        $tdCol1 = $dom->createElement('td');
        $aSelectAll = $dom->createElement('a');
        $aSelectAll->setAttribute('href', '#');
        $aSelectAll->setAttribute('onclick', 'javascript:checkAll(true);');
        $aSelectAll->appendChild($dom->createTextNode(_('Select all')));
        $aUnselectAll = $dom->createElement('a');
        $aUnselectAll->setAttribute('href', '#');
        $aUnselectAll->setAttribute('onclick', 'javascript:checkAll(false);');
        $aUnselectAll->appendChild($dom->createTextNode(_('Unselect all')));
        $tdCol1->appendChild($aSelectAll);
        $tdCol1->appendChild($dom->createTextNode(' / '));
        $tdCol1->appendChild($aUnselectAll);

        $tdCol2 = $dom->createElement('td', '&nbsp;---&gt;&nbsp;');

        $tdCol3 = $dom->createElement('td');
        $selectMultiAction = $dom->createElement('select');
        $selectMultiAction->setAttribute('name', 'action');
        $optionEmpty = $dom->createElement('option', '--');
        $optionEmpty->setAttribute('value', '');
        $optionDelete = $dom->createElement('option', _('Delete'));
        $optionDelete->setAttribute('value', 'confirm_drop');
        $selectMultiAction->appendChild($optionEmpty);
        $selectMultiAction->appendChild($optionDelete);
        $inputSubmit = $dom->createElement('input');
        $inputSubmit->setAttribute('type', 'submit');
        $inputSubmit->setAttribute('value', _('Execute'));
        $inputHiddenServer = $dom->createElement('input');
        $inputHiddenServer->setAttribute('type', 'hidden');
        $inputHiddenServer->setAttribute('name', 'server');
        $inputHiddenServer->setAttribute('value', $serverSession?->id() ?? '');
        $tdCol3->appendChild($selectMultiAction);
        $tdCol3->appendChild($inputSubmit);
        $tdCol3->appendChild($inputHiddenServer);

        $trRow1->appendChild($tdCol1);
        $trRow1->appendChild($tdCol2);
        $trRow1->appendChild($tdCol3);
        $tBody->appendChild($trRow1);

        $table->appendChild($tHead);
        $table->appendChild($tBody);

        return $table;
    }

    /**
     * @param array<array{'url': string, 'url-params'?: array<string, string>, 'label': string}> $navLinks
     */
    public static function buildNavLinks(\DOMDocument $dom, array $navLinks): \DOMElement
    {
        $ul = $dom->createElement('ul');
        $ul->setAttribute('class', 'navlink');

        foreach ($navLinks as $navLink) {
            $li = $dom->createElement('li');
            $a = $dom->createElement('a', $navLink['label']);
            $href = $navLink['url'];

            if (isset($navLink['url-params'])) {
                $href .= '?' . http_build_query($navLink['url-params']);
            }

            $a->setAttribute('href', $href);
            $li->appendChild($a);
            $ul->appendChild($li);
        }

        return $ul;
    }

    /**
     * @param string $activeTab 'intro'|'servers'
     */
    public static function buildRootTabs(\DOMDocument $dom, string $activeTab): \DOMElement
    {
        LastTabs::remember('root', $activeTab);

        $tableTabs = $dom->createElement('table');
        $tableTabs->setAttribute('class', 'tabs');
        $trTabs = $dom->createElement('tr');
        $tdTab = $dom->createElement('td');
        $tdTab->setAttribute('style', 'width: 50%');
        $tdTab->setAttribute('class', $activeTab === 'intro' ? 'tab active' : 'tab');
        $aTab = $dom->createElement('a');
        $aTab->setAttribute('href', 'intro.php');
        $spanIcon = $dom->createElement('span');
        $spanIcon->setAttribute('class', 'icon');
        $imgIcon = $dom->createElement('img');
        $imgIcon->setAttribute('src', Config::getIcon('Introduction'));
        $imgIcon->setAttribute('alt', _('Introduction'));
        $spanIcon->appendChild($imgIcon);
        $aTab->appendChild($spanIcon);
        $spanLabel = $dom->createElement('span', _('Introduction'));
        $spanLabel->setAttribute('class', 'label');
        $aTab->appendChild($spanLabel);
        $tdTab->appendChild($aTab);
        $trTabs->appendChild($tdTab);
        $tdTab = $dom->createElement('td');
        $tdTab->setAttribute('style', 'width: 50%');
        $tdTab->setAttribute('class', $activeTab === 'servers' ? 'tab active' : 'tab');
        $aTab = $dom->createElement('a');
        $aTab->setAttribute('href', 'servers.php');
        $spanIcon = $dom->createElement('span');
        $spanIcon->setAttribute('class', 'icon');
        $imgIcon = $dom->createElement('img');
        $imgIcon->setAttribute('src', Config::getIcon('Servers'));
        $imgIcon->setAttribute('alt', _('Servers'));
        $spanIcon->appendChild($imgIcon);
        $aTab->appendChild($spanIcon);
        $spanLabel = $dom->createElement('span', _('Servers'));
        $spanLabel->setAttribute('class', 'label');
        $aTab->appendChild($spanLabel);
        $tdTab->appendChild($aTab);
        $trTabs->appendChild($tdTab);
        $tableTabs->appendChild($trTabs);

        return $tableTabs;
    }

    /**
     * The tabs of the pages about one schema, as in the legacy Misc::getNavTabs('schema').
     *
     * @param string $activeTab The value of a SchemaSection.
     * @param ?bool $showAdvanced Whether to show the tabs from Aggregates to Conversions; show_advanced by default.
     */
    public static function buildSchemaTabs(
        \DOMDocument $dom,
        string $serverId,
        string $database,
        string $schema,
        string $activeTab,
        ?bool $showAdvanced = null,
    ): \DOMElement {
        // redirect.php?subject=schema opens the tab that was used last.
        LastTabs::remember('schema', $activeTab);

        $urlParams = [
            'database' => $database,
            'schema' => $schema,
            'server' => $serverId,
            'subject' => 'schema',
        ];
        $tabs = array_map(
            static fn (SchemaSection $section): array => [
                $section->value,
                $section->label(),
                $section->icon(),
                $section->url(),
                $section->helpPage(),
                $section->urlParams(),
            ],
            SchemaSection::shown($showAdvanced ?? Config::showAdvanced()),
        );

        return self::buildObjectTabs($dom, $serverId, $tabs, $activeTab, $urlParams);
    }

    /**
     * Like the legacy Misc::getNavTabs('server'), which showed a login without the superuser attribute the tab of its
     * account in place of the one of the roles.
     *
     * @param string $activeTab 'databases'|'roles'|'account'|'tablespaces'|'export'
     */
    public static function buildServerDatabasesTabs(\DOMDocument $dom, string $serverId, string $activeTab): \DOMElement
    {
        // Without a login, which the page leads to before it shows the tabs, like for a superuser.
        $isSuperUser = PhpPgAdminConnection::createFromServerSession(
            Logins::serverSession($serverId, Config::getServers()),
        )?->isSuperUser() ?? true;

        $tabLinks = [
            [
                'help' => [
                    'url' => 'help.php',
                    'url-params' => [
                        'help' => 'pg.database',
                        'server' => $serverId,
                    ],
                ],
                'icon' => 'Databases',
                'id' => 'databases',
                'label' => _('Databases'),
                'url' => 'all_db.php',
                'url-params' => [
                    'server' => $serverId,
                    'subject' => 'server',
                ],
            ],
            $isSuperUser
                ? [
                    'help' => [
                        'url' => 'help.php',
                        'url-params' => [
                            'help' => 'pg.role',
                            'server' => $serverId,
                        ],
                    ],
                    'icon' => 'Roles',
                    'id' => 'roles',
                    'label' => _('Roles'),
                    'url' => 'roles.php',
                    'url-params' => [
                        'server' => $serverId,
                        'subject' => 'server',
                    ],
                ]
                : [
                    'help' => [
                        'url' => 'help.php',
                        'url-params' => [
                            'help' => 'pg.role',
                            'server' => $serverId,
                        ],
                    ],
                    'icon' => 'User',
                    'id' => 'account',
                    'label' => _('Account'),
                    'url' => 'account.php',
                    'url-params' => [
                        'server' => $serverId,
                        'subject' => 'server',
                    ],
                ],
            [
                'help' => [
                    'url' => 'help.php',
                    'url-params' => [
                        'help' => 'pg.tablespace',
                        'server' => $serverId,
                    ],
                ],
                'icon' => 'Tablespaces',
                'id' => 'tablespaces',
                'label' => _('Tablespaces'),
                'url' => 'tablespaces.php',
                'url-params' => [
                    'server' => $serverId,
                    'subject' => 'server',
                ],
            ],
            [
                'icon' => 'Export',
                'id' => 'export',
                'label' => _('Export'),
                'url' => 'all_db_export.php',
                'url-params' => [
                    'server' => $serverId,
                ],
            ],
        ];

        LastTabs::remember('server', $activeTab);

        // Like the legacy Misc::printTabs(), which counted the hidden tab of the roles or of the account.
        return self::buildTabs($dom, $tabLinks, $activeTab, '20%');
    }

    /**
     * The tabs of the window that the SQL and the Find link of the top bar open, as in the legacy
     * Misc::getNavTabs('popup'). Not remembered like the tabs of other pages, as redirect.php leads to none of them.
     *
     * @param string $activeTab 'sql'|'find'
     */
    public static function buildSqlWindowTabs(
        \DOMDocument $dom,
        string $serverId,
        string $activeTab,
        ?string $database = null,
        ?string $schema = null,
    ): \DOMElement {
        $urlParams = [
            'server' => $serverId,
            'subject' => 'schema',
        ];

        if (!is_null($database)) {
            $urlParams['database'] = $database;
        }

        if (!is_null($schema)) {
            $urlParams['schema'] = $schema;
        }

        $tabLinks = [
            [
                'help' => [
                    'url' => 'help.php',
                    'url-params' => [
                        'help' => 'pg.sql',
                        'server' => $serverId,
                    ],
                ],
                'icon' => 'SqlEditor',
                'id' => 'sql',
                'label' => _('SQL'),
                'url' => 'sqledit.php',
                'url-params' => array_merge($urlParams, ['action' => 'sql']),
            ],
            [
                'icon' => 'Search',
                'id' => 'find',
                'label' => _('Find'),
                'url' => 'sqledit.php',
                'url-params' => array_merge($urlParams, ['action' => 'find']),
            ],
        ];

        return self::buildTabs($dom, $tabLinks, $activeTab, '50%');
    }

    /**
     * @param array{
     *  'id': string,
     *  'label-text': string,
     *  'value': array{
     *      'content'?: bool|null,
     *      'disabled'?: bool,
     *      'readonly'?: bool,
     *      'required'?: bool,
     *  },
     * } $specs
     */
    public static function buildTableRowForCheckboxFormular(\DOMDocument $dom, array $specs): \DOMElement
    {
        $tr = $dom->createElement('tr');

        $tdCol1Class = 'data left';

        if ($specs['value']['required'] ?? false) {
            $tdCol1Class .= ' required';
        }

        $tdCol1 = $dom->createElement('th');
        $tdCol1->setAttribute('class', $tdCol1Class);
        $label = $dom->createElement('label');
        $label->setAttribute('for', $specs['id']);
        $label->appendChild($dom->createTextNode($specs['label-text']));
        $tdCol1->appendChild($label);
        $tdCol2 = $dom->createElement('td');
        $tdCol2->setAttribute('class', 'data1');

        $input = $dom->createElement('input');
        $input->setAttribute('type', 'checkbox');
        $input->setAttribute('id', $specs['id']);
        $input->setAttribute('name', $specs['id']);

        if (isset($specs['value']['disabled']) && $specs['value']['disabled']) {
            $input->setAttribute('disabled', 'disabled');
        }

        if (isset($specs['value']['readonly']) && $specs['value']['readonly']) {
            $input->setAttribute('readonly', 'readonly');
        }

        if (isset($specs['value']['content']) && $specs['value']['content']) {
            $input->setAttribute('checked', 'checked');
        }

        $tdCol2->appendChild($input);

        $tr->appendChild($tdCol1);
        $tr->appendChild($tdCol2);

        return $tr;
    }

    /**
     * @param array{
     *  'id': string,
     *  'label-text': string,
     *  'value': array{
     *      'content'?: int|float|string|\DateTimeInterface|null,
     *      'disabled'?: bool,
     *      'max-length'?: int,
     *      'readonly'?: bool,
     *      'required'?: bool,
     *      'type'?: 'date'|'datetime-local'|'number'|'password'|'text',
     *  },
     * } $specs
     */
    public static function buildTableRowForInputFormular(\DOMDocument $dom, array $specs): \DOMElement
    {
        $tr = $dom->createElement('tr');

        $tdCol1Class = 'data left';

        if ($specs['value']['required'] ?? false) {
            $tdCol1Class .= ' required';
        }

        $tdCol1 = $dom->createElement('th');
        $tdCol1->setAttribute('class', $tdCol1Class);
        $label = $dom->createElement('label');
        $label->setAttribute('for', $specs['id']);
        $label->appendChild($dom->createTextNode($specs['label-text']));
        $tdCol1->appendChild($label);
        $tdCol2 = $dom->createElement('td');
        $tdCol2->setAttribute('class', 'data1');
        $valueType = $specs['value']['type'] ?? 'text';

        $input = $dom->createElement('input');
        $input->setAttribute('type', $valueType);
        $input->setAttribute('id', $specs['id']);
        $input->setAttribute('name', $specs['id']);

        if (isset($specs['value']['max-length'])) {
            $input->setAttribute('maxlength', (string)$specs['value']['max-length']);
        }

        if (isset($specs['value']['disabled']) && $specs['value']['disabled']) {
            $input->setAttribute('disabled', 'disabled');
        }

        if (isset($specs['value']['readonly']) && $specs['value']['readonly']) {
            $input->setAttribute('readonly', 'readonly');
        }

        if (isset($specs['value']['content'])) {
            if ($valueType === 'date' && $specs['value']['content'] instanceof \DateTimeInterface) {
                $input->setAttribute('value', $specs['value']['content']->format('Y-m-d'));
            } elseif ($valueType === 'datetime-local' && $specs['value']['content'] instanceof \DateTimeInterface) {
                $input->setAttribute('value', $specs['value']['content']->format('Y-m-d\TH:i'));
            } elseif ($valueType === 'number' && is_numeric($specs['value']['content'])) {
                $input->setAttribute('value', (string)$specs['value']['content']);
            } elseif (is_string($specs['value']['content'])) {
                $input->setAttribute('value', $specs['value']['content']);
            }
        }

        $tdCol2->appendChild($input);

        $tr->appendChild($tdCol1);
        $tr->appendChild($tdCol2);

        return $tr;
    }

    /**
     * With 'is-encoded', the options have their values encoded with rawurlencode(), as an attribute can lose characters
     * of a name. The page that gets the form has to decode them.
     *
     * @param array{
     *  'id': string,
     *  'label-text': string,
     *  'value': array{
     *      'disabled'?: bool,
     *      'is-encoded'?: bool,
     *      'is-multiple'?: bool,
     *      'readonly'?: bool,
     *      'required'?: bool,
     *      'selected-values'?: array<string>,
     *      'values'?: array<string>,
     *  },
     * } $specs
     */
    public static function buildTableRowForSelectionFormular(\DOMDocument $dom, array $specs): \DOMElement
    {
        $tr = $dom->createElement('tr');

        $tdCol1Class = 'data left';

        if ($specs['value']['required'] ?? false) {
            $tdCol1Class .= ' required';
        }

        $tdCol1 = $dom->createElement('th');
        $tdCol1->setAttribute('class', $tdCol1Class);
        $label = $dom->createElement('label');
        $label->setAttribute('for', $specs['id']);
        $label->appendChild($dom->createTextNode($specs['label-text']));
        $tdCol1->appendChild($label);
        $tdCol2 = $dom->createElement('td');
        $tdCol2->setAttribute('class', 'data1');

        $selectionIsMultiple = $specs['value']['is-multiple'] ?? true;
        $select = $dom->createElement('select');
        $select->setAttribute('id', $specs['id']);
        $select->setAttribute('name', $specs['id']);

        if ($selectionIsMultiple) {
            $select->setAttribute('multiple', 'multiple');
        }

        if (isset($specs['value']['values'])) {
            $selectedValues = $specs['value']['selected-values'] ?? [];
            $isEncoded = $specs['value']['is-encoded'] ?? false;

            if ($selectionIsMultiple) {
                $select->setAttribute('size', (string)min(10, count($specs['value']['values'])));
            }

            foreach ($specs['value']['values'] as $selectionValue) {
                $option = $dom->createElement('option');
                $option->setAttribute('value', $isEncoded ? rawurlencode($selectionValue) : $selectionValue);

                if (in_array($selectionValue, $selectedValues, true)) {
                    $option->setAttribute('selected', 'selected');
                }

                $option->appendChild($dom->createTextNode($selectionValue));
                $select->appendChild($option);
            }
        }

        $tdCol2->appendChild($select);

        $tr->appendChild($tdCol1);
        $tr->appendChild($tdCol2);

        return $tr;
    }

    /**
     * @param array{
     *  'id': string,
     *  'label-text': string,
     *  'value': array{
     *      'cols'?: int,
     *      'content'?: string|null,
     *      'disabled'?: bool,
     *      'readonly'?: bool,
     *      'required'?: bool,
     *      'rows'?: int,
     *  },
     * } $specs
     */
    public static function buildTableRowForTextareaFormular(\DOMDocument $dom, array $specs): \DOMElement
    {
        $tr = $dom->createElement('tr');

        $tdCol1Class = 'data left';

        if ($specs['value']['required'] ?? false) {
            $tdCol1Class .= ' required';
        }

        $tdCol1 = $dom->createElement('th');
        $tdCol1->setAttribute('class', $tdCol1Class);
        $label = $dom->createElement('label');
        $label->setAttribute('for', $specs['id']);
        $label->appendChild($dom->createTextNode($specs['label-text']));
        $tdCol1->appendChild($label);
        $tdCol2 = $dom->createElement('td');
        $tdCol2->setAttribute('class', 'data1');

        $textarea = self::buildTextarea($dom, $specs['value']['content'] ?? '');
        $textarea->setAttribute('id', $specs['id']);
        $textarea->setAttribute('name', $specs['id']);

        if (isset($specs['value']['disabled']) && $specs['value']['disabled']) {
            $textarea->setAttribute('disabled', 'disabled');
        }

        if (isset($specs['value']['readonly']) && $specs['value']['readonly']) {
            $textarea->setAttribute('readonly', 'readonly');
        }

        if (isset($specs['value']['cols'])) {
            $textarea->setAttribute('cols', (string)$specs['value']['cols']);
        }

        if (isset($specs['value']['rows'])) {
            $textarea->setAttribute('rows', (string)$specs['value']['rows']);
        }

        $tdCol2->appendChild($textarea);

        $tr->appendChild($tdCol1);
        $tr->appendChild($tdCol2);

        return $tr;
    }

    /**
     * The HTML parser drops a line break right after the start tag of a textarea, so the text starts with an extra
     * one. Without it, a text that starts with a line break would lose it.
     *
     * Depending on the version of libxml2, DOMDocument leaves the control characters of a text out of the HTML, though
     * browsers show and post them. Without them, a form that posts the text unedited would change it. DOMDocument
     * writes a CDATA section as it is, so only the control characters are in one, and the rest is still escaped.
     */
    public static function buildTextarea(\DOMDocument $dom, string $text): \DOMElement
    {
        $textarea = $dom->createElement('textarea');
        // Tab, line feed and carriage return need no CDATA section. Every second part is a run of the others.
        $parts = preg_split('/([\x01-\x08\x0B\x0C\x0E-\x1F]+)/', "\n" . $text, flags: PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts ?: [] as $index => $part) {
            $textarea->appendChild(
                $index % 2 === 0
                    ? $dom->createTextNode($part)
                    : $dom->createCDATASection($part),
            );
        }

        return $textarea;
    }

    /**
     * @param ?string $database The database of the page, which the SQL, History and Find links lead to.
     * @param ?string $schema The schema of the page, which these links pass on.
     */
    public static function buildTopBar(
        \DOMDocument $dom,
        ?string $database = null,
        ?string $schema = null,
    ): \DOMElement {
        $divWrapper = $dom->createElement('div');

        if (!Config::extraSessionSecurity()) {
            $divAlertBanner = $dom->createElement('div');
            $divAlertBanner->setAttribute('class', 'alert-banner');
            $pAlertBanner = $dom->createElement('p');
            $aAlertBanner = $dom->createElement('a');
            $aAlertBanner->setAttribute(
                'href',
                'https://www.php.net/manual/en/session.configuration.php#ini.session.cookie-samesite',
            );
            $aAlertBanner->setAttribute('target', '_blank');
            $aAlertBanner->setAttribute('rel', 'noopener noreferrer');
            $aAlertBanner->appendChild($dom->createTextNode(
                _('You are running phpPgAdmin with session security disabled. This is a potential security risk!'),
            ));
            $pAlertBanner->appendChild($aAlertBanner);
            $divAlertBanner->appendChild($pAlertBanner);

            $divWrapper->appendChild($divAlertBanner);
        }

        $divTopbar = $dom->createElement('div');
        $divTopbar->setAttribute('class', 'topbar');
        $tableTopbar = $dom->createElement('table');
        $tableTopbar->setAttribute('style', 'width: 100%');
        $trTopbar = $dom->createElement('tr');

        $serverSession = DTOServerSession::createFromRequestParameter();

        if (!is_null($serverSession)) {
            $topLeftContent = sprintf(
                _("%s running on %s:%s -- You are logged in as user \"%s\""),
                '<span class="platform">' . htmlspecialchars((string)$serverSession->Platform) . '</span>',
                '<span class="host">' . htmlspecialchars((string)$serverSession->Host) . '</span>',
                '<span class="port">' . $serverSession->Port->Value . '</span>',
                '<span class="username">' . htmlspecialchars((string)$serverSession->Username) . '</span>',
            );
            $fragment = $dom->createDocumentFragment();
            $fragment->appendXML($topLeftContent);
            $tdTopbar = $dom->createElement('td');
            $tdTopbar->appendChild($fragment);
            $trTopbar->appendChild($tdTopbar);

            $trTopbar->appendChild(self::buildTopBarLinks($dom, $serverSession, $database, $schema));
        } else {
            $tdTopbar = $dom->createElement('td');
            $spanAppname = $dom->createElement('span', Website::APP_NAME);
            $spanAppname->setAttribute('class', 'appname');
            $spanVersion = $dom->createElement('span', Website::APP_VERSION);
            $spanVersion->setAttribute('class', 'version');
            $tdTopbar->appendChild($spanAppname);
            $tdTopbar->appendChild($dom->createTextNode(' '));
            $tdTopbar->appendChild($spanVersion);
            $trTopbar->appendChild($tdTopbar);
        }

        $tableTopbar->appendChild($trTopbar);
        $divTopbar->appendChild($tableTopbar);

        $divWrapper->appendChild($divTopbar);

        return $divWrapper;
    }

    /**
     * @param array<TrailSubject> $subjects
     */
    public static function buildTrail(\DOMDocument $dom, array $subjects = []): \DOMElement
    {
        $divTrail = $dom->createElement('div');
        $divTrail->setAttribute('class', 'trail');
        $tableTrail = $dom->createElement('table');
        $trTrail = $dom->createElement('tr');
        $tdTrail = $dom->createElement('td');
        $tdTrail->setAttribute('class', 'crumb');
        $aTrail = $dom->createElement('a');
        $aTrail->setAttribute('href', 'redirect.php?subject=root');
        $spanIcon = $dom->createElement('span');
        $spanIcon->setAttribute('class', 'icon');
        $imgIcon = $dom->createElement('img');
        $imgIcon->setAttribute('src', Config::getIcon('Introduction'));
        $imgIcon->setAttribute('alt', 'Database Root');
        $spanIcon->appendChild($imgIcon);
        $aTrail->appendChild($spanIcon);
        $spanLabel = $dom->createElement('span', Website::APP_NAME);
        $spanLabel->setAttribute('class', 'label');
        $aTrail->appendChild($spanLabel);
        $aTrail->appendChild($dom->createTextNode(':'));
        $tdTrail->appendChild($aTrail);
        $trTrail->appendChild($tdTrail);
        $tableTrail->appendChild($trTrail);
        $divTrail->appendChild($tableTrail);

        foreach ($subjects as $subject) {
            $trTrail->appendChild(TrailBuilder::buildTrailFor($subject, $dom));
        }

        return $divTrail;
    }

    /**
     * The tabs of the pages about one object of a server, such as a database.
     *
     * @param non-empty-list<array{string, string, string, string, ?string, array<string, string>}> $tabs
     *        Id, label, icon, URL, help page and additional URL parameters.
     * @param array<string, string> $urlParams The URL parameters that all tabs share.
     */
    private static function buildObjectTabs(
        \DOMDocument $dom,
        string $serverId,
        array $tabs,
        string $activeTab,
        array $urlParams,
    ): \DOMElement {
        $tabLinks = [];

        foreach ($tabs as [$id, $label, $icon, $url, $help, $additionalUrlParams]) {
            $tabLinks[] = [
                'help' => is_null($help)
                    ? null
                    : [
                        'url' => 'help.php',
                        'url-params' => [
                            'help' => $help,
                            'server' => $serverId,
                        ],
                    ],
                'icon' => $icon,
                'id' => $id,
                'label' => $label,
                'url' => $url,
                'url-params' => array_merge($urlParams, $additionalUrlParams),
            ];
        }

        // Rounded down like the legacy Misc::printTabs().
        return self::buildTabs($dom, $tabLinks, $activeTab, intdiv(100, count($tabLinks)) . '%');
    }

    /**
     * @param array<array{
     *  'help'?: array{'url': string, 'url-params': array<string, string>}|null,
     *  'icon': string,
     *  'id': string,
     *  'label': string,
     *  'url': string,
     *  'url-params': array<string, string>,
     * }> $tabLinks
     */
    private static function buildTabs(\DOMDocument $dom, array $tabLinks, string $activeTab, string $width): \DOMElement
    {
        $table = $dom->createElement('table');
        $table->setAttribute('class', 'tabs');

        $tBody = $dom->createElement('tbody');
        $tr = $dom->createElement('tr');

        foreach ($tabLinks as $tabLink) {
            $td = $dom->createElement('td');
            $tdClass = 'tab';

            if ($tabLink['id'] === $activeTab) {
                $tdClass .= ' active';
            }

            $td->setAttribute('class', $tdClass);
            $td->setAttribute('style', "width: {$width}");

            $href = $tabLink['url'] . '?' . http_build_query($tabLink['url-params']);

            $a = $dom->createElement('a');
            $a->setAttribute('href', $href);
            $spanIcon = $dom->createElement('span');
            $spanIcon->setAttribute('class', 'icon');
            $imgIcon = $dom->createElement('img');
            $imgIcon->setAttribute('src', Config::getIcon($tabLink['icon']));
            $imgIcon->setAttribute('alt', $tabLink['label']);
            $spanIcon->appendChild($imgIcon);
            $spanLabel = $dom->createElement('span', $tabLink['label']);
            $spanLabel->setAttribute('class', 'label');
            $a->appendChild($spanIcon);
            $a->appendChild($spanLabel);
            $td->appendChild($a);

            if (isset($tabLink['help'])) {
                $aHelp = self::buildHelpLink(
                    dom: $dom,
                    url: $tabLink['help']['url'],
                    urlParams: $tabLink['help']['url-params'],
                );
                $td->appendChild($aHelp);
            }

            $tr->appendChild($td);
        }

        $tBody->appendChild($tr);

        $table->appendChild($tBody);

        return $table;
    }

    private static function buildTopBarLinks(
        \DOMDocument $dom,
        ServerSession $serverSession,
        ?string $database,
        ?string $schema,
    ): \DOMElement {
        $tableCell = $dom->createElement('td');
        $tableCell->setAttribute('style', 'text-align: right;');

        $ulTopLinks = $dom->createElement('ul');
        $ulTopLinks->setAttribute('class', 'toplink');

        // Like the legacy Misc::getRequestVars('table'), which the links of Misc::printTopbar() take.
        $requestParams = [
            'server' => $serverSession->id(),
            'subject' => 'table',
        ];

        if (!is_null($database)) {
            $requestParams['database'] = $database;
        }

        if (!is_null($schema)) {
            $requestParams['schema'] = $schema;
        }

        // The windows js/topbar.js opens the links in, named after the server like in the legacy Misc::printTopbar(),
        // so that the links of another server open in another window. The SQL and the Find link share one.
        $sqlWindow = 'sqledit:' . $serverSession->id();

        $topLinks = [];
        $topLinks['sql'] = [
            'target' => 'sqledit',
            'text' => _('SQL'),
            'url' => 'sqledit.php',
            'url-params' => array_merge($requestParams, ['action' => 'sql']),
            'window' => $sqlWindow,
        ];
        $topLinks['history'] = [
            'text' => _('History'),
            'url' => 'history.php',
            'url-params' => $requestParams,
            'window' => 'history:' . $serverSession->id(),
        ];
        $topLinks['find'] = [
            'target' => 'sqledit',
            'text' => _('Find'),
            'url' => 'sqledit.php',
            'url-params' => array_merge($requestParams, ['action' => 'find']),
            'window' => $sqlWindow,
        ];
        $topLinks['logout'] = [
            'text' => _('Logout'),
            'url' => 'server-logout.php',
            'url-params' => [
                'id' => $serverSession->id(),
            ],
        ];

        foreach ($topLinks as $key => $link) {
            $li = $dom->createElement('li');
            $a = $dom->createElement('a', $link['text']);
            $a->setAttribute('href', $link['url'] . '?' . http_build_query($link['url-params']));

            if (isset($link['target'])) {
                $a->setAttribute('target', $link['target']);
            }

            if (isset($link['window'])) {
                $a->setAttribute('data-window', $link['window']);
            }

            $a->setAttribute('id', 'toplink_' . $key);
            $li->appendChild($a);
            $ulTopLinks->appendChild($li);
        }

        $tableCell->appendChild($ulTopLinks);

        // Like the script of the legacy Misc::printTopbar(), which comes with the links.
        $script = $dom->createElement('script');
        $script->setAttribute('src', 'js/topbar.js');
        $script->setAttribute('type', 'text/javascript');
        $tableCell->appendChild($script);

        return $tableCell;
    }
}
