<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use PhpPgAdmin\Enums\SchemaSection;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider};
use PHPUnit\Framework\TestCase;

#[CoversClass(SchemaSection::class)]
final class SchemaSectionTest extends TestCase
{
    /**
     * @param array<string, string> $urlParams
     */
    #[DataProvider('sections')]
    public function testEachSectionHasItsLabelIconPageAndHelp(
        SchemaSection $section,
        string $label,
        string $icon,
        string $url,
        array $urlParams,
        ?string $helpPage,
    ): void {
        self::assertSame(
            [$label, $icon, $url, $urlParams, $helpPage],
            [$section->label(), $section->icon(), $section->url(), $section->urlParams(), $section->helpPage()],
        );
    }

    public function testAllSectionsButPrivilegesAndExportHaveANodeInTheBrowserTree(): void
    {
        self::assertSame(
            [SchemaSection::Privileges, SchemaSection::Export],
            array_values(
                array_filter(
                    SchemaSection::cases(),
                    static fn (SchemaSection $section): bool => !$section->hasTreeNode(),
                ),
            ),
        );
    }

    public function testWithShowAdvancedAllSectionsAreShownInTheOrderOfTheLegacyTabs(): void
    {
        self::assertSame(
            [
                'tables',
                'views',
                'sequences',
                'functions',
                'fulltext',
                'domains',
                'aggregates',
                'types',
                'operators',
                'opclasses',
                'conversions',
                'privileges',
                'export',
            ],
            array_map(static fn (SchemaSection $section): string => $section->value, SchemaSection::shown(true)),
        );
    }

    public function testWithoutShowAdvancedTheSectionsFromAggregatesToConversionsAreHidden(): void
    {
        self::assertSame(
            ['tables', 'views', 'sequences', 'functions', 'fulltext', 'domains', 'privileges', 'export'],
            array_map(static fn (SchemaSection $section): string => $section->value, SchemaSection::shown(false)),
        );
    }

    /**
     * Section, label, icon, page, additional URL parameters and help page, as in the legacy
     * Misc::getNavTabs('schema'). A list, because phpcbf sorts the keys of keyed arrays.
     *
     * @return list<array{SchemaSection, string, string, string, array<string, string>, ?string}>
     */
    public static function sections(): array
    {
        return [
            [SchemaSection::Tables, 'Tables', 'Tables', 'tables.php', [], 'pg.table'],
            [SchemaSection::Views, 'Views', 'Views', 'views.php', [], 'pg.view'],
            [SchemaSection::Sequences, 'Sequences', 'Sequences', 'sequences.php', [], 'pg.sequence'],
            [SchemaSection::Functions, 'Functions', 'Functions', 'functions.php', [], 'pg.function'],
            [SchemaSection::FullTextSearch, 'Full Text Search', 'Fts', 'fulltext.php', [], 'pg.fts'],
            [SchemaSection::Domains, 'Domains', 'Domains', 'domains.php', [], 'pg.domain'],
            [SchemaSection::Aggregates, 'Aggregates', 'Aggregates', 'aggregates.php', [], 'pg.aggregate'],
            [SchemaSection::Types, 'Types', 'Types', 'types.php', [], 'pg.type'],
            [SchemaSection::Operators, 'Operators', 'Operators', 'operators.php', [], 'pg.operator'],
            [SchemaSection::OpClasses, 'Op Classes', 'OperatorClasses', 'opclasses.php', [], 'pg.opclass'],
            [SchemaSection::Conversions, 'Conversions', 'Conversions', 'conversions.php', [], 'pg.conversion'],
            [SchemaSection::Privileges, 'Privileges', 'Privileges', 'privileges.php', [], 'pg.privilege'],
            [SchemaSection::Export, 'Export', 'Export', 'schemas.php', ['action' => 'export'], null],
        ];
    }
}
