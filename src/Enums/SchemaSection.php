<?php

declare(strict_types=1);

namespace PhpPgAdmin\Enums;

/**
 * The sections of a schema, which the pages of a schema show as tabs and the browser tree as nodes of the schema, like
 * the legacy Misc::getNavTabs('schema').
 */
enum SchemaSection: string
{
    case Tables = 'tables';
    case Views = 'views';
    case Sequences = 'sequences';
    case Functions = 'functions';
    case FullTextSearch = 'fulltext';
    case Domains = 'domains';
    case Aggregates = 'aggregates';
    case Types = 'types';
    case Operators = 'operators';
    case OpClasses = 'opclasses';
    case Conversions = 'conversions';
    case Privileges = 'privileges';
    case Export = 'export';

    /**
     * Whether the node of a schema in the browser tree has a node for the section.
     */
    public function hasTreeNode(): bool
    {
        return match ($this) {
            self::Privileges, self::Export => false,
            default => true,
        };
    }

    public function helpPage(): ?string
    {
        return match ($this) {
            self::Tables => 'pg.table',
            self::Views => 'pg.view',
            self::Sequences => 'pg.sequence',
            self::Functions => 'pg.function',
            self::FullTextSearch => 'pg.fts',
            self::Domains => 'pg.domain',
            self::Aggregates => 'pg.aggregate',
            self::Types => 'pg.type',
            self::Operators => 'pg.operator',
            self::OpClasses => 'pg.opclass',
            self::Conversions => 'pg.conversion',
            self::Privileges => 'pg.privilege',
            self::Export => null,
        };
    }

    /**
     * The name of the icon, for Config::getIcon().
     */
    public function icon(): string
    {
        return match ($this) {
            self::Tables => 'Tables',
            self::Views => 'Views',
            self::Sequences => 'Sequences',
            self::Functions => 'Functions',
            self::FullTextSearch => 'Fts',
            self::Domains => 'Domains',
            self::Aggregates => 'Aggregates',
            self::Types => 'Types',
            self::Operators => 'Operators',
            self::OpClasses => 'OperatorClasses',
            self::Conversions => 'Conversions',
            self::Privileges => 'Privileges',
            self::Export => 'Export',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Tables => _('Tables'),
            self::Views => _('Views'),
            self::Sequences => _('Sequences'),
            self::Functions => _('Functions'),
            self::FullTextSearch => _('Full Text Search'),
            self::Domains => _('Domains'),
            self::Aggregates => _('Aggregates'),
            self::Types => _('Types'),
            self::Operators => _('Operators'),
            self::OpClasses => _('Op Classes'),
            self::Conversions => _('Conversions'),
            self::Privileges => _('Privileges'),
            self::Export => _('Export'),
        };
    }

    /**
     * The page of the section, which takes the server, the database and the schema besides the parameters of
     * urlParams().
     */
    public function url(): string
    {
        return match ($this) {
            self::Tables => 'tables.php',
            self::Views => 'views.php',
            self::Sequences => 'sequences.php',
            self::Functions => 'functions.php',
            self::FullTextSearch => 'fulltext.php',
            self::Domains => 'domains.php',
            self::Aggregates => 'aggregates.php',
            self::Types => 'types.php',
            self::Operators => 'operators.php',
            self::OpClasses => 'opclasses.php',
            self::Conversions => 'conversions.php',
            self::Privileges => 'privileges.php',
            self::Export => 'schemas.php',
        };
    }

    /**
     * @return array<string, string>
     */
    public function urlParams(): array
    {
        return match ($this) {
            self::Export => ['action' => 'export'],
            default => [],
        };
    }

    /**
     * The sections in their order, the advanced ones only with show_advanced.
     *
     * @return non-empty-list<self>
     */
    public static function shown(bool $showAdvanced): array
    {
        $advancedSections = $showAdvanced
            ? [self::Aggregates, self::Types, self::Operators, self::OpClasses, self::Conversions]
            : [];

        return [
            self::Tables,
            self::Views,
            self::Sequences,
            self::Functions,
            self::FullTextSearch,
            self::Domains,
            ...$advancedSections,
            self::Privileges,
            self::Export,
        ];
    }
}
