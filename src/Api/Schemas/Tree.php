<?php

declare(strict_types=1);

namespace PhpPgAdmin\Api\Schemas;

use PhpPgAdmin\{Config, Language as Locale, Session};
use PhpPgAdmin\Enums\SchemaSection;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;

/**
 * The node of a schema in the browser tree, loaded from schemas.php?action=subtree, with a node for each section of
 * the schema.
 */
final class Tree
{
    public function __construct()
    {
        Session::start();

        // Like Website: the sections are translated.
        Locale::setLocale(Config::locale());
        bindtextdomain('messages', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'locale');
    }

    public function outputXmlTree(): void
    {
        $dom = self::buildXmlTree(
            RequestParameter::getString('server') ?? '',
            RequestParameter::getString('database') ?? '',
            RequestParameter::getString('schema') ?? '',
            Config::showAdvanced(),
        );

        header('Content-Type: text/xml; charset=UTF-8');
        header('Cache-Control: no-cache');
        echo $dom->saveXML();
    }

    /**
     * @param bool $showAdvanced Whether to show the nodes from Aggregates to Conversions.
     */
    public static function buildXmlTree(
        string $serverId,
        string $database,
        string $schema,
        bool $showAdvanced,
    ): \DOMDocument {
        $dom = new \DOMDocument('1.0', 'utf-8');

        $root = $dom->createElement('tree');
        $urlParams = [
            'database' => $database,
            'schema' => $schema,
            'server' => $serverId,
            'subject' => 'schema',
        ];

        $sections = array_filter(
            SchemaSection::shown($showAdvanced),
            static fn (SchemaSection $section): bool => $section->hasTreeNode(),
        );

        foreach ($sections as $section) {
            $icon = Config::getIcon($section->icon());

            $tree = $dom->createElement('tree');
            $tree->setAttribute('text', $section->label());
            $tree->setAttribute('action', $section->url() . '?' . http_build_query($urlParams));
            // The node of the section loads its own nodes from the page of the section.
            $tree->setAttribute('src', $section->url() . '?' . http_build_query(['action' => 'tree', ...$urlParams]));
            $tree->setAttribute('icon', $icon);
            $tree->setAttribute('openicon', $icon);
            $root->appendChild($tree);
        }

        $dom->appendChild($root);

        return $dom;
    }
}
