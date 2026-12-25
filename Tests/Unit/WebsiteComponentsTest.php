<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpPgAdmin\{Config, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\DDD\Entities\Server;
use PhpPgAdmin\DDD\ValueObjects\Server\Name;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\{PageBody, TestEnvironment};

#[CoversClass(WebsiteComponents::class)]
final class WebsiteComponentsTest extends TestCase
{
    private const DATABASE = 'my "db"';
    private const FUNCTION_SIGNATURE = 'my "function" (integer)';
    private const SCHEMA = 'my "schema"';
    private const SERVER_ID = '127.0.0.1:5432:allow';

    /**
     * A server of the test configuration, which the top bar needs. Not the running server, whose host depends on the
     * environment.
     */
    private const TOP_BAR_PLATFORM = 'PostgreSQL 17.0';
    private const TOP_BAR_SERVER_ID = TestEnvironment::NOT_RUNNING_SERVER_HOST . ':'
        . TestEnvironment::NOT_RUNNING_SERVER_PORT . ':allow';

    /**
     * The windows the links of the top bar open in, named after the server like in the legacy Misc::printTopbar().
     * The SQL and the Find link share one.
     */
    private const HISTORY_WINDOW = 'history:' . self::TOP_BAR_SERVER_ID;
    private const SQL_WINDOW = 'sqledit:' . self::TOP_BAR_SERVER_ID;

    /**
     * Id, label, icon, URL path, additional URL parameters and help page of the tabs, in the order of the legacy
     * Misc::getNavTabs('database'). A list, because phpcbf sorts the keys of keyed arrays.
     */
    private const DATABASE_TABS = [
        ['schemas', 'Schemas', 'Schemas', 'schemas.php', [], 'pg.schema'],
        ['sql', 'SQL', 'SqlEditor', 'database.php', ['action' => 'sql', 'new' => '1'], 'pg.sql'],
        ['find', 'Find', 'Search', 'database.php', ['action' => 'find'], null],
        ['variables', 'Variables', 'Variables', 'database.php', ['action' => 'variables'], 'pg.variable'],
        ['processes', 'Processes', 'Processes', 'database.php', ['action' => 'processes'], 'pg.process'],
        ['locks', 'Locks', 'Key', 'database.php', ['action' => 'locks'], 'pg.locks'],
        ['admin', 'Admin', 'Admin', 'database.php', ['action' => 'admin'], null],
        ['privileges', 'Privileges', 'Privileges', 'privileges.php', [], 'pg.privilege'],
        ['languages', 'Languages', 'Languages', 'languages.php', [], 'pg.language'],
        ['casts', 'Casts', 'Casts', 'casts.php', [], 'pg.cast'],
        ['export', 'Export', 'Export', 'database.php', ['action' => 'export'], null],
    ];

    /**
     * Only shown with show_advanced, as in the legacy Misc::getNavTabs('database').
     */
    private const ADVANCED_DATABASE_TABS = ['casts', 'languages'];

    /**
     * Label, icon, URL path, additional URL parameters and help page of the tabs, in the order of the legacy
     * Misc::getNavTabs('schema').
     */
    private const SCHEMA_TABS = [
        ['Tables', 'Tables', 'tables.php', [], 'pg.table'],
        ['Views', 'Views', 'views.php', [], 'pg.view'],
        ['Sequences', 'Sequences', 'sequences.php', [], 'pg.sequence'],
        ['Functions', 'Functions', 'functions.php', [], 'pg.function'],
        ['Full Text Search', 'Fts', 'fulltext.php', [], 'pg.fts'],
        ['Domains', 'Domains', 'domains.php', [], 'pg.domain'],
        ['Aggregates', 'Aggregates', 'aggregates.php', [], 'pg.aggregate'],
        ['Types', 'Types', 'types.php', [], 'pg.type'],
        ['Operators', 'Operators', 'operators.php', [], 'pg.operator'],
        ['Op Classes', 'OperatorClasses', 'opclasses.php', [], 'pg.opclass'],
        ['Conversions', 'Conversions', 'conversions.php', [], 'pg.conversion'],
        ['Privileges', 'Privileges', 'privileges.php', [], 'pg.privilege'],
        ['Export', 'Export', 'schemas.php', ['action' => 'export'], null],
    ];

    public function testDatabaseTabsLabels(): void
    {
        $tabs = self::buildDatabaseTabs(activeTab: 'languages', showAdvanced: true);

        self::assertSame(
            array_column(self::DATABASE_TABS, 1),
            array_map(static fn (\DOMElement $tab): string => self::tabLabel($tab), $tabs),
        );
    }

    public function testDatabaseTabsWithoutShowAdvancedHideTheAdvancedTabs(): void
    {
        $tabs = self::buildDatabaseTabs(activeTab: 'schemas', showAdvanced: false);

        $expectedLabels = [];

        foreach (self::DATABASE_TABS as [$id, $label]) {
            if (!in_array($id, self::ADVANCED_DATABASE_TABS, true)) {
                $expectedLabels[] = $label;
            }
        }

        self::assertSame(
            $expectedLabels,
            array_map(static fn (\DOMElement $tab): string => self::tabLabel($tab), $tabs),
        );
    }

    /**
     * @param array<string, string> $additionalUrlParams
     */
    #[DataProvider('databaseTabs')]
    public function testDatabaseTabLink(
        string $id,
        string $label,
        string $icon,
        string $urlPath,
        array $additionalUrlParams,
    ): void {
        $tab = self::databaseTab($id);
        $link = self::firstElement($tab, 'a');

        $expectedParams = array_merge(
            [
                'database' => self::DATABASE,
                'server' => self::SERVER_ID,
                'subject' => 'database',
            ],
            $additionalUrlParams,
        );
        ksort($expectedParams);

        $url = self::parseUrl($link->getAttribute('href'));
        self::assertSame($urlPath, $url['path']);
        self::assertSame($expectedParams, $url['params']);

        $iconSpans = self::elementsByClass($link, 'span', 'icon');
        self::assertCount(1, $iconSpans);

        $img = self::firstElement($iconSpans[0], 'img');
        self::assertSame("images/themes/default/{$icon}.png", $img->getAttribute('src'));
        self::assertSame($label, $img->getAttribute('alt'));
    }

    #[DataProvider('databaseTabHelpPages')]
    public function testDatabaseTabHelpLink(string $id, ?string $help): void
    {
        $helpLinks = self::elementsByClass(self::databaseTab($id), 'a', 'help');

        if (is_null($help)) {
            self::assertSame([], $helpLinks);

            return;
        }

        self::assertCount(1, $helpLinks);
        self::assertSame('Help', $helpLinks[0]->getAttribute('title'));
        self::assertSame('phppgadminhelp', $helpLinks[0]->getAttribute('target'));
        self::assertSame(
            [
                'params' => [
                    'help' => $help,
                    'server' => self::SERVER_ID,
                ],
                'path' => 'help.php',
            ],
            self::parseUrl($helpLinks[0]->getAttribute('href')),
        );
    }

    public function testDatabaseTabsMarkOnlyTheActiveTab(): void
    {
        $tabs = self::buildDatabaseTabs(activeTab: 'languages', showAdvanced: true);

        $classes = [];

        foreach ($tabs as $tab) {
            $classes[self::tabLabel($tab)] = $tab->getAttribute('class');
        }

        $expectedClasses = array_fill_keys(array_column(self::DATABASE_TABS, 1), 'tab');
        $expectedClasses['Languages'] = 'tab active';

        self::assertSame($expectedClasses, $classes);
    }

    public function testDatabaseTabsShareTheWidth(): void
    {
        $allTabs = self::buildDatabaseTabs(activeTab: 'schemas', showAdvanced: true);
        $basicTabs = self::buildDatabaseTabs(activeTab: 'schemas', showAdvanced: false);

        // 100 / 11 tabs and 100 / 9 tabs, rounded down like the legacy Misc::printTabs().
        self::assertSame(['width: 9%'], array_values(array_unique(self::styles($allTabs))));
        self::assertSame(['width: 11%'], array_values(array_unique(self::styles($basicTabs))));
    }

    public function testDatabaseTabsRememberTheActiveTab(): void
    {
        $_SESSION = [
            'webdbLastTab' => [
                'server' => 'databases',
            ],
        ];

        self::buildDatabaseTabs(activeTab: 'languages', showAdvanced: true);

        // redirect.php?subject=database returns to the last tab, like after the legacy Misc::printTabs().
        $lastTabs = $_SESSION['webdbLastTab'] ?? null;
        self::assertIsArray($lastTabs);
        self::assertCount(2, $lastTabs);
        self::assertSame('languages', $lastTabs['database'] ?? null);
        self::assertSame('databases', $lastTabs['server'] ?? null, 'Other tabs are kept.');
    }

    public function testDatabaseTabsRememberTheActiveTabInANewSession(): void
    {
        $_SESSION = [];

        self::buildDatabaseTabs(activeTab: 'languages', showAdvanced: true);

        self::assertSame(['database' => 'languages'], $_SESSION['webdbLastTab']);
    }

    public function testDatabasesTableHasAColumnForEachValueAndThreeForTheActions(): void
    {
        $table = self::databasesTableWithoutALogin();

        self::assertSame('width: 100%;', $table->getAttribute('style'));

        $headings = PageBody::query($table, './thead/tr/th');

        self::assertSame(
            [
                '',
                'Database',
                'Owner',
                'Encoding',
                'Collation',
                'Character Type',
                'Tablespace',
                'Size',
                'Actions',
                'Comment',
            ],
            array_map(static fn (\DOMElement $heading): string => $heading->textContent, $headings),
        );
        // The first column holds the checkboxes of the rows.
        self::assertSame(
            ['', 'data', 'data', 'data', 'data', 'data', 'data', 'data', 'data', 'data'],
            array_map(static fn (\DOMElement $heading): string => $heading->getAttribute('class'), $headings),
        );
        self::assertSame(
            ['', '', '', '', '', '', '', '', '3', ''],
            array_map(static fn (\DOMElement $heading): string => $heading->getAttribute('colspan'), $headings),
        );
    }

    public function testDatabasesTableWithoutALoginHasNoRows(): void
    {
        $table = self::databasesTableWithoutALogin();

        self::assertCount(1, PageBody::query($table, './tbody'));
        self::assertSame([], PageBody::query($table, './tbody/tr'));
    }

    public function testFunctionTabs(): void
    {
        $tabs = [];

        foreach (self::buildFunctionTabs(activeTab: 'definition') as $tab) {
            $link = self::firstElement($tab, 'a');
            $icon = self::firstElement($link, 'img');

            $tabs[] = [
                'class' => $tab->getAttribute('class'),
                'helpLinks' => count(self::elementsByClass($tab, 'a', 'help')),
                'icon' => $icon->getAttribute('src'),
                'iconText' => $icon->getAttribute('alt'),
                'label' => self::tabLabel($tab),
                'style' => $tab->getAttribute('style'),
                'url' => self::parseUrl($link->getAttribute('href')),
            ];
        }

        $functionParams = [
            'database' => self::DATABASE,
            'function' => self::FUNCTION_SIGNATURE,
            'function_oid' => '16384',
            'schema' => self::SCHEMA,
            'server' => self::SERVER_ID,
            'subject' => 'function',
        ];

        // Like the legacy Misc::getNavTabs('function'), without help pages.
        self::assertSame(
            [
                [
                    'class' => 'tab active',
                    'helpLinks' => 0,
                    'icon' => 'images/themes/default/Definition.png',
                    'iconText' => 'Definition',
                    'label' => 'Definition',
                    'style' => 'width: 50%',
                    'url' => [
                        'params' => ['action' => 'properties', ...$functionParams],
                        'path' => 'functions.php',
                    ],
                ],
                [
                    'class' => 'tab',
                    'helpLinks' => 0,
                    'icon' => 'images/themes/default/Privileges.png',
                    'iconText' => 'Privileges',
                    'label' => 'Privileges',
                    'style' => 'width: 50%',
                    'url' => [
                        'params' => $functionParams,
                        'path' => 'privileges.php',
                    ],
                ],
            ],
            $tabs,
        );
    }

    public function testFunctionTabsRememberTheActiveTabAndKeepTheTabsOfOtherSections(): void
    {
        $_SESSION = [
            'webdbLastTab' => [
                'function' => 'privileges',
                'schema' => 'functions',
            ],
        ];

        self::buildFunctionTabs(activeTab: 'definition');

        // redirect.php?subject=function returns to the last tab, like after the legacy Misc::printTabs().
        self::assertSame(['function' => 'definition', 'schema' => 'functions'], $_SESSION['webdbLastTab']);
    }

    public function testSchemaTabs(): void
    {
        $tabs = [];

        foreach (self::buildSchemaTabs(activeTab: 'functions', showAdvanced: true) as $tab) {
            $link = self::firstElement($tab, 'a');
            $icon = self::firstElement($link, 'img');

            $tabs[] = [
                'help' => array_map(
                    static fn (\DOMElement $helpLink): array => self::parseUrl($helpLink->getAttribute('href')),
                    self::elementsByClass($tab, 'a', 'help'),
                ),
                'icon' => $icon->getAttribute('src'),
                'iconText' => $icon->getAttribute('alt'),
                'label' => self::tabLabel($tab),
                'url' => self::parseUrl($link->getAttribute('href')),
            ];
        }

        $expectedTabs = [];

        foreach (self::SCHEMA_TABS as [$label, $icon, $urlPath, $additionalUrlParams, $help]) {
            $expectedTabs[] = [
                'help' => is_null($help)
                    ? []
                    : [
                        [
                            'params' => ['help' => $help, 'server' => self::SERVER_ID],
                            'path' => 'help.php',
                        ],
                    ],
                'icon' => "images/themes/default/{$icon}.png",
                'iconText' => $label,
                'label' => $label,
                'url' => [
                    'params' => [
                        ...$additionalUrlParams,
                        'database' => self::DATABASE,
                        'schema' => self::SCHEMA,
                        'server' => self::SERVER_ID,
                        'subject' => 'schema',
                    ],
                    'path' => $urlPath,
                ],
            ];
        }

        self::assertSame($expectedTabs, $tabs);
    }

    public function testSchemaTabsWithoutShowAdvancedHideTheAdvancedTabs(): void
    {
        self::assertSame(
            [
                'Tables',
                'Views',
                'Sequences',
                'Functions',
                'Full Text Search',
                'Domains',
                'Privileges',
                'Export',
            ],
            array_map(
                static fn (\DOMElement $tab): string => self::tabLabel($tab),
                self::buildSchemaTabs(activeTab: 'functions', showAdvanced: false),
            ),
        );
    }

    /**
     * The id of a tab shows only in the tab that it marks as the active one.
     */
    #[DataProvider('schemaTabIds')]
    public function testSchemaTabsMarkOnlyTheActiveTab(string $activeTab, string $expectedLabel): void
    {
        $activeLabels = [];

        foreach (self::buildSchemaTabs($activeTab, showAdvanced: true) as $tab) {
            if ($tab->getAttribute('class') === 'tab active') {
                $activeLabels[] = self::tabLabel($tab);
            }
        }

        self::assertSame([$expectedLabel], $activeLabels);
    }

    public function testSchemaTabsShareTheWidth(): void
    {
        $allTabs = self::buildSchemaTabs(activeTab: 'functions', showAdvanced: true);
        $basicTabs = self::buildSchemaTabs(activeTab: 'functions', showAdvanced: false);

        // 100 / 13 tabs and 100 / 8 tabs, rounded down.
        self::assertSame(['width: 7%'], array_values(array_unique(self::styles($allTabs))));
        self::assertSame(['width: 12%'], array_values(array_unique(self::styles($basicTabs))));
    }

    public function testSchemaTabsRememberTheActiveTabAndKeepTheTabsOfOtherSections(): void
    {
        $_SESSION = [
            'webdbLastTab' => [
                'database' => 'processes',
                'schema' => 'tables',
            ],
        ];

        self::buildSchemaTabs(activeTab: 'functions', showAdvanced: true);

        // redirect.php?subject=schema returns to the last tab, like after the legacy Misc::printTabs().
        self::assertSame(['database' => 'processes', 'schema' => 'functions'], $_SESSION['webdbLastTab']);
    }

    /**
     * Characterizes the server tabs, which share the rendering with the database tabs. Without a login, they are the
     * ones of a superuser.
     */
    public function testServerTabs(): void
    {
        $table = self::buildServerTabs(activeTab: 'roles');

        self::assertSame('tabs', $table->getAttribute('class'));

        $tabs = [];

        foreach (self::elementsByClass($table, 'td', 'tab') as $tab) {
            $link = self::firstElement($tab, 'a');
            $helpLinks = self::elementsByClass($tab, 'a', 'help');

            $tabs[] = [
                'class' => $tab->getAttribute('class'),
                'help' => array_map(
                    static fn (\DOMElement $helpLink): array => self::parseUrl($helpLink->getAttribute('href')),
                    $helpLinks,
                ),
                'icon' => self::firstElement($link, 'img')->getAttribute('src'),
                'label' => self::tabLabel($tab),
                'style' => $tab->getAttribute('style'),
                'url' => self::parseUrl($link->getAttribute('href')),
            ];
        }

        $helpLink = static fn (string $help): array => [
            [
                'params' => [
                    'help' => $help,
                    'server' => self::SERVER_ID,
                ],
                'path' => 'help.php',
            ],
        ];

        self::assertSame(
            [
                [
                    'class' => 'tab',
                    'help' => $helpLink('pg.database'),
                    'icon' => 'images/themes/default/Databases.png',
                    'label' => 'Databases',
                    'style' => 'width: 20%',
                    'url' => [
                        'params' => ['server' => self::SERVER_ID, 'subject' => 'server'],
                        'path' => 'all_db.php',
                    ],
                ],
                [
                    'class' => 'tab active',
                    'help' => $helpLink('pg.role'),
                    'icon' => 'images/themes/default/Roles.png',
                    'label' => 'Roles',
                    'style' => 'width: 20%',
                    'url' => [
                        'params' => ['server' => self::SERVER_ID, 'subject' => 'server'],
                        'path' => 'roles.php',
                    ],
                ],
                [
                    'class' => 'tab',
                    'help' => $helpLink('pg.tablespace'),
                    'icon' => 'images/themes/default/Tablespaces.png',
                    'label' => 'Tablespaces',
                    'style' => 'width: 20%',
                    'url' => [
                        'params' => ['server' => self::SERVER_ID, 'subject' => 'server'],
                        'path' => 'tablespaces.php',
                    ],
                ],
                [
                    'class' => 'tab',
                    'help' => [],
                    'icon' => 'images/themes/default/Export.png',
                    'label' => 'Export',
                    'style' => 'width: 20%',
                    'url' => [
                        'params' => ['server' => self::SERVER_ID],
                        'path' => 'all_db_export.php',
                    ],
                ],
            ],
            $tabs,
        );
    }

    #[DataProvider('serverTabs')]
    public function testServerTabsRememberTheActiveTabAndKeepTheTabsOfOtherSections(string $activeTab): void
    {
        $_SESSION = [
            'webdbLastTab' => [
                'database' => 'processes',
                'server' => 'users',
            ],
        ];

        self::buildServerTabs($activeTab);

        // Like after the legacy Misc::printTabs().
        self::assertSame(['database' => 'processes', 'server' => $activeTab], $_SESSION['webdbLastTab']);
    }

    /**
     * Like the legacy Misc::getNavTabs('popup').
     */
    public function testSqlWindowTabs(): void
    {
        $tabs = [];

        foreach (self::buildSqlWindowTabs(activeTab: 'sql') as $tab) {
            $link = self::firstElement($tab, 'a');

            $tabs[] = [
                'help' => array_map(
                    static fn (\DOMElement $helpLink): array => self::parseUrl($helpLink->getAttribute('href')),
                    self::elementsByClass($tab, 'a', 'help'),
                ),
                'icon' => self::firstElement($link, 'img')->getAttribute('src'),
                'label' => self::tabLabel($tab),
                'style' => $tab->getAttribute('style'),
                'url' => self::parseUrl($link->getAttribute('href')),
            ];
        }

        self::assertSame(
            [
                [
                    'help' => [
                        [
                            'params' => ['help' => 'pg.sql', 'server' => self::SERVER_ID],
                            'path' => 'help.php',
                        ],
                    ],
                    'icon' => 'images/themes/default/SqlEditor.png',
                    'label' => 'SQL',
                    'style' => 'width: 50%',
                    'url' => [
                        'params' => ['action' => 'sql', 'server' => self::SERVER_ID, 'subject' => 'schema'],
                        'path' => 'sqledit.php',
                    ],
                ],
                [
                    'help' => [],
                    'icon' => 'images/themes/default/Search.png',
                    'label' => 'Find',
                    'style' => 'width: 50%',
                    'url' => [
                        'params' => ['action' => 'find', 'server' => self::SERVER_ID, 'subject' => 'schema'],
                        'path' => 'sqledit.php',
                    ],
                ],
            ],
            $tabs,
        );
    }

    /**
     * @param array<string, string> $urlParams
     */
    #[DataProvider('databasesAndSchemasOfTheSqlWindow')]
    public function testSqlWindowTabsKeepTheDatabaseAndTheSchema(
        ?string $database,
        ?string $schema,
        array $urlParams,
    ): void {
        $tabs = [];

        foreach (self::buildSqlWindowTabs(activeTab: 'sql', database: $database, schema: $schema) as $tab) {
            $tabs[] = self::parseUrl(self::firstElement($tab, 'a')->getAttribute('href'))['params'];
        }

        self::assertSame(
            [
                ['action' => 'sql', ...$urlParams, 'server' => self::SERVER_ID, 'subject' => 'schema'],
                ['action' => 'find', ...$urlParams, 'server' => self::SERVER_ID, 'subject' => 'schema'],
            ],
            $tabs,
        );
    }

    /**
     * @param list<string> $expectedClasses
     */
    #[DataProvider('sqlWindowTabClasses')]
    public function testSqlWindowTabsMarkOnlyTheActiveTab(string $activeTab, array $expectedClasses): void
    {
        self::assertSame(
            $expectedClasses,
            array_map(
                static fn (\DOMElement $tab): string => $tab->getAttribute('class'),
                self::buildSqlWindowTabs($activeTab),
            ),
        );
    }

    public function testSqlWindowTabsAreNotRemembered(): void
    {
        $_SESSION = [
            'webdbLastTab' => [
                'server' => 'roles',
            ],
        ];

        self::buildSqlWindowTabs(activeTab: 'sql');

        // redirect.php leads to none of them, so the legacy Misc::printTabs() didn't remember them either.
        self::assertSame(['server' => 'roles'], $_SESSION['webdbLastTab']);
    }

    /**
     * Characterizes the tabs of intro.php and servers.php.
     */
    public function testRootTabs(): void
    {
        $tabs = [];

        foreach (self::buildRootTabs(activeTab: 'intro') as $tab) {
            $link = PageBody::onlyElement($tab, 'a');
            $icons = PageBody::query($link, './span[@class="icon"]/img');

            self::assertCount(1, $icons);

            $tabs[] = [
                'icon' => $icons[0]->getAttribute('src'),
                'iconText' => $icons[0]->getAttribute('alt'),
                'label' => self::tabLabel($tab),
                'style' => $tab->getAttribute('style'),
                'url' => $link->getAttribute('href'),
            ];
        }

        self::assertSame(
            [
                [
                    'icon' => 'images/themes/default/Introduction.png',
                    'iconText' => 'Introduction',
                    'label' => 'Introduction',
                    'style' => 'width: 50%',
                    'url' => 'intro.php',
                ],
                [
                    'icon' => 'images/themes/default/Servers.png',
                    'iconText' => 'Servers',
                    'label' => 'Servers',
                    'style' => 'width: 50%',
                    'url' => 'servers.php',
                ],
            ],
            $tabs,
        );
    }

    /**
     * @param list<string> $expectedClasses
     */
    #[DataProvider('rootTabClasses')]
    public function testRootTabsMarkOnlyTheActiveTab(string $activeTab, array $expectedClasses): void
    {
        self::assertSame(
            $expectedClasses,
            array_map(
                static fn (\DOMElement $tab): string => $tab->getAttribute('class'),
                self::buildRootTabs($activeTab),
            ),
        );
    }

    public function testRootTabsRememberTheActiveTabAndKeepTheTabsOfOtherSections(): void
    {
        $_SESSION = [
            'webdbLastTab' => [
                'database' => 'processes',
                'root' => 'intro',
                'table' => 'indexes',
            ],
        ];

        self::buildRootTabs(activeTab: 'servers');

        // redirect.php returns to the tabs of the other sections, like after the legacy Misc::printTabs().
        self::assertSame(
            ['database' => 'processes', 'root' => 'servers', 'table' => 'indexes'],
            $_SESSION['webdbLastTab'],
        );
    }

    public function testRootTabsRememberTheActiveTabInANewSession(): void
    {
        $_SESSION = [];

        self::buildRootTabs(activeTab: 'servers');

        self::assertSame(['root' => 'servers'], $_SESSION['webdbLastTab']);
    }

    public function testTopBarLinksOfADatabasePageOpenTheDatabase(): void
    {
        // Like the legacy Misc::printTopbar(), whose links take the database of the request (getRequestVars()).
        self::assertSame(
            [
                'toplink_find' => [
                    'params' => [
                        'action' => 'find',
                        'database' => self::DATABASE,
                        'server' => self::TOP_BAR_SERVER_ID,
                        'subject' => 'table',
                    ],
                    'path' => 'sqledit.php',
                    'target' => 'sqledit',
                    'window' => self::SQL_WINDOW,
                ],
                'toplink_history' => [
                    'params' => [
                        'database' => self::DATABASE,
                        'server' => self::TOP_BAR_SERVER_ID,
                        'subject' => 'table',
                    ],
                    'path' => 'history.php',
                    'target' => '',
                    'window' => self::HISTORY_WINDOW,
                ],
                'toplink_logout' => [
                    'params' => ['id' => self::TOP_BAR_SERVER_ID],
                    'path' => 'server-logout.php',
                    'target' => '',
                    'window' => '',
                ],
                'toplink_sql' => [
                    'params' => [
                        'action' => 'sql',
                        'database' => self::DATABASE,
                        'server' => self::TOP_BAR_SERVER_ID,
                        'subject' => 'table',
                    ],
                    'path' => 'sqledit.php',
                    'target' => 'sqledit',
                    'window' => self::SQL_WINDOW,
                ],
            ],
            self::topBarLinks(database: self::DATABASE),
        );
    }

    public function testTopBarLinksOfASchemaPagePassOnTheSchema(): void
    {
        $schemas = array_map(
            static fn (array $link): mixed => $link['params']['schema'] ?? null,
            self::topBarLinks(database: self::DATABASE, schema: self::SCHEMA),
        );

        self::assertSame(
            [
                'toplink_find' => self::SCHEMA,
                'toplink_history' => self::SCHEMA,
                'toplink_logout' => null,
                'toplink_sql' => self::SCHEMA,
            ],
            $schemas,
        );
    }

    public function testTopBarLinksOfAServerPageOpenTheServer(): void
    {
        self::assertSame(
            [
                'toplink_find' => [
                    'params' => [
                        'action' => 'find',
                        'server' => self::TOP_BAR_SERVER_ID,
                        'subject' => 'table',
                    ],
                    'path' => 'sqledit.php',
                    'target' => 'sqledit',
                    'window' => self::SQL_WINDOW,
                ],
                'toplink_history' => [
                    'params' => [
                        'server' => self::TOP_BAR_SERVER_ID,
                        'subject' => 'table',
                    ],
                    'path' => 'history.php',
                    'target' => '',
                    'window' => self::HISTORY_WINDOW,
                ],
                'toplink_logout' => [
                    'params' => ['id' => self::TOP_BAR_SERVER_ID],
                    'path' => 'server-logout.php',
                    'target' => '',
                    'window' => '',
                ],
                'toplink_sql' => [
                    'params' => [
                        'action' => 'sql',
                        'server' => self::TOP_BAR_SERVER_ID,
                        'subject' => 'table',
                    ],
                    'path' => 'sqledit.php',
                    'target' => 'sqledit',
                    'window' => self::SQL_WINDOW,
                ],
            ],
            self::topBarLinks(),
        );
    }

    public function testTopBarShowsWhoIsLoggedIn(): void
    {
        $topBar = self::loggedInTopBar();

        // Session security is on in the test configuration.
        self::assertSame([], self::elementsByClass($topBar, 'div', 'alert-banner'));

        $topBarDivs = self::elementsByClass($topBar, 'div', 'topbar');
        self::assertCount(1, $topBarDivs);

        $table = self::firstElement($topBarDivs[0], 'table');
        self::assertSame('width: 100%', $table->getAttribute('style'));

        $cells = $table->getElementsByTagName('td');
        self::assertCount(2, $cells);

        self::assertSame(
            [
                'host' => [TestEnvironment::NOT_RUNNING_SERVER_HOST],
                'platform' => [self::TOP_BAR_PLATFORM],
                'port' => [(string)TestEnvironment::NOT_RUNNING_SERVER_PORT],
                'username' => ['postgres'],
            ],
            self::spanTexts(self::item($cells, 0), ['host', 'platform', 'port', 'username']),
        );
        self::assertSame('text-align: right;', self::item($cells, 1)->getAttribute('style'));
    }

    public function testTopBarLoadsTheScriptThatOpensTheLinksInTheirWindows(): void
    {
        $scripts = self::loggedInTopBar()->getElementsByTagName('script');

        self::assertCount(1, $scripts);
        self::assertSame('js/topbar.js', self::item($scripts, 0)->getAttribute('src'));
        self::assertSame('text/javascript', self::item($scripts, 0)->getAttribute('type'));
    }

    public function testTopBarWithoutALoginShowsTheAppWithoutLinks(): void
    {
        $dom = new \DOMDocument();
        $topBar = WebsiteComponents::buildTopBar($dom);
        $dom->appendChild($topBar);

        $cells = $topBar->getElementsByTagName('td');
        self::assertCount(1, $cells);
        // Like the legacy Misc::printTopbar() without a login.
        self::assertSame(Website::APP_NAME . ' ' . Website::APP_VERSION, self::item($cells, 0)->textContent);
        self::assertSame(
            ['appname' => [Website::APP_NAME], 'version' => [Website::APP_VERSION]],
            self::spanTexts(self::item($cells, 0), ['appname', 'version']),
        );
        self::assertSame([], self::elementsByClass($topBar, 'ul', 'toplink'));
        self::assertCount(0, $topBar->getElementsByTagName('script'));
    }

    public function testTrailStartsWithTheRootOfPhpPgAdmin(): void
    {
        $crumbs = self::trailCrumbs([]);

        self::assertCount(1, $crumbs);

        $link = PageBody::onlyElement($crumbs[0], 'a');
        $icons = PageBody::query($link, './span[@class="icon"]/img');

        self::assertSame('redirect.php?subject=root', $link->getAttribute('href'));
        self::assertCount(1, $icons);
        self::assertSame('images/themes/default/Introduction.png', $icons[0]->getAttribute('src'));
        self::assertSame('Database Root', $icons[0]->getAttribute('alt'));
        self::assertSame([Website::APP_NAME], self::labelsOf($crumbs[0]));
        self::assertSame(Website::APP_NAME . ':', $link->textContent);
    }

    public function testTrailOfAServerLinksToTheServerAndNamesTheServerOfTheLogin(): void
    {
        // With a bare &, which the trail shows as it is.
        self::logInToAServerNamed('R&D production');

        $crumbs = self::trailCrumbs([TrailSubject::Server]);

        self::assertCount(2, $crumbs);

        $links = PageBody::query($crumbs[1], './a');

        self::assertCount(2, $links);

        $icons = PageBody::query($links[0], './span[@class="icon"]/img');

        self::assertSame(
            'redirect.php?server=127.0.0.1%3A5432%3Aallow&subject=server',
            $links[0]->getAttribute('href'),
        );
        self::assertSame('Server', $links[0]->getAttribute('title'));
        self::assertCount(1, $icons);
        self::assertSame('images/themes/default/Server.png', $icons[0]->getAttribute('src'));
        self::assertSame('Server', $icons[0]->getAttribute('alt'));
        self::assertSame(['R&D production'], self::labelsOf($crumbs[1]));
        self::assertSame('help', $links[1]->getAttribute('class'));
        self::assertSame('help.php?help=pg.server&server=127.0.0.1%3A5432%3Aallow', $links[1]->getAttribute('href'));
        self::assertSame(': ', $crumbs[1]->lastChild?->textContent);
    }

    public function testTrailOfAServerWithoutALoginNamesNoServer(): void
    {
        $_GET['server'] = self::SERVER_ID;

        $crumbs = self::trailCrumbs([TrailSubject::Server]);

        self::assertCount(2, $crumbs);
        self::assertSame(
            'redirect.php?server=127.0.0.1%3A5432%3Aallow&subject=server',
            PageBody::query($crumbs[1], './a')[0]->getAttribute('href'),
        );
        self::assertSame([''], self::labelsOf($crumbs[1]));
    }

    public function testTrailHasTheCrumbsOfTheSubjectsInTheirOrder(): void
    {
        $_GET = ['database' => self::DATABASE, 'server' => self::SERVER_ID];

        // The crumb of the root has no title.
        self::assertSame(
            ['', 'Server', 'Database'],
            array_map(
                static fn (\DOMElement $crumb): string => PageBody::query($crumb, './a')[0]->getAttribute('title'),
                self::trailCrumbs([TrailSubject::Server, TrailSubject::Database]),
            ),
        );
    }

    public function testBrowserReloadScriptReloadsTheBrowserFrame(): void
    {
        $dom = new \DOMDocument();
        $script = WebsiteComponents::buildBrowserReloadScript($dom);

        self::assertSame('script', $script->tagName);
        self::assertSame('text/javascript', $script->getAttribute('type'));
        // Like the legacy Misc::printReload(); index.php names the iframe of the browser tree "browser".
        self::assertSame('parent.frames.browser.location.reload();', $script->textContent);
    }

    public function testMessageIsAParagraphThatShowsItsTextAsItIs(): void
    {
        $message = WebsiteComponents::buildMessage(new \DOMDocument(), 'Database "R&D" <dropped>.');

        self::assertSame('p', $message->tagName);
        // The themes style the messages by this class.
        self::assertSame('message', $message->getAttribute('class'));
        self::assertSame('Database "R&D" <dropped>.', $message->textContent);
        self::assertSame(0, $message->childElementCount);
    }

    public function testMessageShowsEachLineOnALineOfItsOwn(): void
    {
        $message = WebsiteComponents::buildMessage(new \DOMDocument(), "first line\nsecond line");

        self::assertSame(
            [['#text', 'first line'], ['br', ''], ['#text', 'second line']],
            array_map(
                static fn (\DOMNode $node): array => [$node->nodeName, $node->textContent],
                iterator_to_array($message->childNodes),
            ),
        );
    }

    #[DataProvider('textsThatStartWithALineBreak')]
    public function testTextareaKeepsTheLineBreakItsTextStartsWith(string $text): void
    {
        $textarea = WebsiteComponents::buildTextarea(new \DOMDocument(), $text);

        self::assertSame('textarea', $textarea->tagName);
        self::assertSame($text, PageBody::textareaText($textarea));
    }

    /**
     * Tab, line feed and carriage return are control characters as well, but DOMDocument writes them itself.
     */
    public function testTextareaIsWrittenWithTheControlCharactersOfItsText(): void
    {
        $controlCharacters = implode('', array_map(chr(...), [...range(0x01, 0x08), 0x0B, 0x0C, ...range(0x0E, 0x1F)]));
        $dom = new \DOMDocument();

        $textarea = WebsiteComponents::buildTextarea($dom, "\f<b>{$controlCharacters}</b>\t&\e");

        self::assertSame(
            "<textarea>\n\f&lt;b&gt;{$controlCharacters}&lt;/b&gt;\t&amp;\e</textarea>",
            $dom->saveHTML($textarea),
        );
    }

    /**
     * @return iterable<string, array{string, string, string, string, array<string, string>}>
     */
    public static function databaseTabs(): iterable
    {
        foreach (self::DATABASE_TABS as [$id, $label, $icon, $urlPath, $additionalUrlParams]) {
            yield $id => [$id, $label, $icon, $urlPath, $additionalUrlParams];
        }
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function databaseTabHelpPages(): iterable
    {
        foreach (self::DATABASE_TABS as [$id, , , , , $help]) {
            yield $id => [$id, $help];
        }
    }

    /**
     * The classes of the tabs of intro.php and servers.php for each active tab.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function rootTabClasses(): array
    {
        return [
            'intro' => ['intro', ['tab active', 'tab']],
            'servers' => ['servers', ['tab', 'tab active']],
        ];
    }

    /**
     * The ids are the ones that redirect.php gets from LastTabs, so they have to stay those of the legacy
     * Misc::getNavTabs('schema').
     *
     * @return array<string, array{string, string}>
     */
    public static function schemaTabIds(): array
    {
        return [
            'aggregates' => ['aggregates', 'Aggregates'],
            'conversions' => ['conversions', 'Conversions'],
            'domains' => ['domains', 'Domains'],
            'export' => ['export', 'Export'],
            'fulltext' => ['fulltext', 'Full Text Search'],
            'functions' => ['functions', 'Functions'],
            'opclasses' => ['opclasses', 'Op Classes'],
            'operators' => ['operators', 'Operators'],
            'privileges' => ['privileges', 'Privileges'],
            'sequences' => ['sequences', 'Sequences'],
            'tables' => ['tables', 'Tables'],
            'types' => ['types', 'Types'],
            'views' => ['views', 'Views'],
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function serverTabs(): iterable
    {
        yield 'all_db.php' => ['databases'];
        yield 'roles.php' => ['roles'];
        yield 'account.php' => ['account'];
        yield 'tablespaces.php' => ['tablespaces'];
        yield 'all_db_export.php' => ['export'];
    }

    /**
     * The database and the schema of the request, and the parameters the tabs of the SQL window keep.
     *
     * @return array<string, array{?string, ?string, array<string, string>}>
     */
    public static function databasesAndSchemasOfTheSqlWindow(): array
    {
        return [
            'database' => [self::DATABASE, null, ['database' => self::DATABASE]],
            'database and schema' => [
                self::DATABASE,
                'my schema',
                ['database' => self::DATABASE, 'schema' => 'my schema'],
            ],
            'neither' => [null, null, []],
        ];
    }

    /**
     * The classes of the tabs of sqledit.php for each active tab.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function sqlWindowTabClasses(): array
    {
        return [
            'find' => ['find', ['tab', 'tab active']],
            'sql' => ['sql', ['tab active', 'tab']],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function textsThatStartWithALineBreak(): array
    {
        return [
            // A browser posts the line breaks of a textarea like this.
            'carriage return and line feed' => ["\r\nfirst line"],
            'line feed' => ["\nfirst line"],
        ];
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
        $_SESSION = [];
        // Config reads the configuration file again.
        (new \ReflectionProperty(Config::class, 'conf'))->setValue(null, null);
    }

    /**
     * @return array<\DOMElement>
     */
    private static function buildDatabaseTabs(string $activeTab, bool $showAdvanced): array
    {
        $dom = new \DOMDocument();
        $table = WebsiteComponents::buildDatabaseTabs(
            dom: $dom,
            serverId: self::SERVER_ID,
            database: self::DATABASE,
            activeTab: $activeTab,
            showAdvanced: $showAdvanced,
        );
        $dom->appendChild($table);

        self::assertSame('table', $table->tagName);
        self::assertSame('tabs', $table->getAttribute('class'));

        return self::elementsByClass($table, 'td', 'tab');
    }

    /**
     * @return list<\DOMElement>
     */
    private static function buildFunctionTabs(string $activeTab): array
    {
        $dom = new \DOMDocument();
        $table = WebsiteComponents::buildFunctionTabs(
            dom: $dom,
            serverId: self::SERVER_ID,
            database: self::DATABASE,
            schema: self::SCHEMA,
            function: self::FUNCTION_SIGNATURE,
            functionOid: '16384',
            activeTab: $activeTab,
        );
        $dom->appendChild($table);

        self::assertSame('table', $table->tagName);
        self::assertSame('tabs', $table->getAttribute('class'));

        return self::elementsByClass($table, 'td', 'tab');
    }

    /**
     * @return list<\DOMElement>
     */
    private static function buildRootTabs(string $activeTab): array
    {
        $dom = new \DOMDocument();
        $table = WebsiteComponents::buildRootTabs($dom, $activeTab);
        $dom->appendChild($table);

        self::assertSame('table', $table->tagName);
        self::assertSame('tabs', $table->getAttribute('class'));

        return self::elementsByClass($table, 'td', 'tab');
    }

    /**
     * @return list<\DOMElement>
     */
    private static function buildSchemaTabs(string $activeTab, bool $showAdvanced): array
    {
        $dom = new \DOMDocument();
        $table = WebsiteComponents::buildSchemaTabs(
            dom: $dom,
            serverId: self::SERVER_ID,
            database: self::DATABASE,
            schema: self::SCHEMA,
            activeTab: $activeTab,
            showAdvanced: $showAdvanced,
        );
        $dom->appendChild($table);

        return self::elementsByClass($table, 'td', 'tab');
    }

    private static function buildServerTabs(string $activeTab): \DOMElement
    {
        $dom = new \DOMDocument();
        $table = WebsiteComponents::buildServerDatabasesTabs($dom, self::SERVER_ID, $activeTab);
        $dom->appendChild($table);

        return $table;
    }

    /**
     * @return list<\DOMElement>
     */
    private static function buildSqlWindowTabs(
        string $activeTab,
        ?string $database = null,
        ?string $schema = null,
    ): array {
        $dom = new \DOMDocument();
        $table = WebsiteComponents::buildSqlWindowTabs(
            dom: $dom,
            serverId: self::SERVER_ID,
            activeTab: $activeTab,
            database: $database,
            schema: $schema,
        );
        $dom->appendChild($table);

        self::assertSame('table', $table->tagName);
        self::assertSame('tabs', $table->getAttribute('class'));

        return self::elementsByClass($table, 'td', 'tab');
    }

    private static function databaseTab(string $id): \DOMElement
    {
        $label = array_column(self::DATABASE_TABS, 1, 0)[$id];

        foreach (self::buildDatabaseTabs(activeTab: 'schemas', showAdvanced: true) as $tab) {
            if (self::tabLabel($tab) === $label) {
                return $tab;
            }
        }

        self::fail("No database tab labelled \"{$label}\".");
    }

    private static function databasesTableWithoutALogin(): \DOMElement
    {
        $dom = new \DOMDocument();
        $table = WebsiteComponents::buildDatabasesTable($dom, null);
        $dom->appendChild($table);

        return $table;
    }

    /**
     * Elements whose class list contains $class.
     *
     * @return list<\DOMElement>
     */
    private static function elementsByClass(\DOMElement $context, string $tagName, string $class): array
    {
        $elements = [];

        foreach ($context->getElementsByTagName($tagName) as $element) {
            if (in_array($class, explode(' ', $element->getAttribute('class')), true)) {
                $elements[] = $element;
            }
        }

        return $elements;
    }

    private static function firstElement(\DOMElement $context, string $tagName): \DOMElement
    {
        $element = $context->getElementsByTagName($tagName)->item(0);

        self::assertInstanceOf(\DOMElement::class, $element, "No <{$tagName}> found.");

        return $element;
    }

    /**
     * @return array{'path': string, 'params': array<mixed>}
     */
    private static function parseUrl(string $url): array
    {
        $params = [];
        parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
        ksort($params);

        return [
            'params' => $params,
            'path' => (string)parse_url($url, PHP_URL_PATH),
        ];
    }

    /**
     * @param \DOMNodeList<\DOMElement> $elements
     */
    private static function item(\DOMNodeList $elements, int $index): \DOMElement
    {
        $element = $elements->item($index);

        self::assertInstanceOf(\DOMElement::class, $element, "No element {$index} found.");

        return $element;
    }

    /**
     * The top bar while one is logged in to the server of the request.
     */
    private static function loggedInTopBar(?string $database = null, ?string $schema = null): \DOMElement
    {
        $_GET['server'] = self::TOP_BAR_SERVER_ID;
        $_SESSION['webdbLogin'] = [
            self::TOP_BAR_SERVER_ID => [
                'password' => '',
                'platform' => self::TOP_BAR_PLATFORM,
                'username' => 'postgres',
            ],
        ];

        $dom = new \DOMDocument();
        $topBar = WebsiteComponents::buildTopBar($dom, database: $database, schema: $schema);
        $dom->appendChild($topBar);

        return $topBar;
    }

    /**
     * The links of the top bar by their id.
     *
     * @return array<string, array{'path': string, 'params': array<mixed>, 'target': string, 'window': string}>
     */
    private static function topBarLinks(?string $database = null, ?string $schema = null): array
    {
        $lists = self::elementsByClass(self::loggedInTopBar($database, $schema), 'ul', 'toplink');
        self::assertCount(1, $lists);

        $links = [];

        foreach ($lists[0]->getElementsByTagName('a') as $link) {
            $links[$link->getAttribute('id')] = [
                ...self::parseUrl($link->getAttribute('href')),
                'target' => $link->getAttribute('target'),
                'window' => $link->getAttribute('data-window'),
            ];
        }

        ksort($links);

        return $links;
    }

    /**
     * The texts of the spans with each of the classes.
     *
     * @param list<string> $classes
     * @return array<string, list<string>>
     */
    private static function spanTexts(\DOMElement $context, array $classes): array
    {
        $texts = [];

        foreach ($classes as $class) {
            $texts[$class] = array_map(
                static fn (\DOMElement $span): string => $span->textContent,
                self::elementsByClass($context, 'span', $class),
            );
        }

        return $texts;
    }

    /**
     * @param array<\DOMElement> $tabs
     * @return array<string>
     */
    private static function styles(array $tabs): array
    {
        return array_map(static fn (\DOMElement $tab): string => $tab->getAttribute('style'), $tabs);
    }

    private static function tabLabel(\DOMElement $tab): string
    {
        $labels = self::elementsByClass($tab, 'span', 'label');

        self::assertCount(1, $labels);

        return $labels[0]->textContent;
    }

    /**
     * Replaces the servers of the test configuration with one of the given name, so the trail does not depend on the
     * names of the test configuration, and logs in to it. Config reads the configuration file only once, so this
     * changes what it read.
     */
    private static function logInToAServerNamed(string $name): void
    {
        $server = new Server(name: new Name($name));
        $conf = new \ReflectionProperty(Config::class, 'conf');
        // Reads the configuration file.
        Config::getServers();
        $configuration = $conf->getValue();
        self::assertIsArray($configuration);
        $conf->setValue(null, ['servers' => [$server]] + $configuration);

        $_GET['server'] = $server->id();
        $_SESSION['webdbLogin'] = [$server->id() => ['password' => '', 'username' => 'postgres']];
    }

    /**
     * The crumbs of the trail, the one of the root first.
     *
     * @param array<TrailSubject> $subjects
     * @return list<\DOMElement>
     */
    private static function trailCrumbs(array $subjects): array
    {
        $dom = new \DOMDocument();
        $trail = WebsiteComponents::buildTrail($dom, $subjects);
        $dom->appendChild($trail);

        self::assertSame('trail', $trail->getAttribute('class'));

        return PageBody::query($trail, './table/tr/td[@class="crumb"]');
    }

    /**
     * @return list<string>
     */
    private static function labelsOf(\DOMElement $crumb): array
    {
        return array_map(
            static fn (\DOMElement $label): string => $label->textContent,
            PageBody::query($crumb, './a/span[@class="label"]'),
        );
    }
}
