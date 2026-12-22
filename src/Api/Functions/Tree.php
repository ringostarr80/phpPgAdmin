<?php

declare(strict_types=1);

namespace PhpPgAdmin\Api\Functions;

use PhpPgAdmin\{Config, Language as Locale, Session};
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;

/**
 * The Functions node of a schema in the browser tree, loaded from functions.php?action=tree.
 */
final class Tree
{
    public function __construct()
    {
        Session::start();

        // Like Website: the node for a schema without functions is translated.
        Locale::setLocale(Config::locale());
        bindtextdomain('messages', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'locale');
    }

    public function outputXmlTree(): void
    {
        $serverId = RequestParameter::getString('server') ?? '';
        $database = RequestParameter::getString('database') ?? '';
        $schema = RequestParameter::getString('schema') ?? '';

        $serverSession = Logins::serverSession($serverId, Config::getServers());
        $connection = $database !== ''
            ? PhpPgAdminConnection::createFromServerSession($serverSession, $database)
            : null;

        $dom = self::buildXmlTree($connection?->getRoutines($schema) ?? [], $serverId, $database);

        header('Content-Type: text/xml; charset=UTF-8');
        header('Cache-Control: no-cache');
        echo $dom->saveXML();
    }

    /**
     * @param array<\PhpPgAdmin\DDD\ValueObjects\Routine> $routines
     * @param string $serverId The server and the database of the routines, which their properties need.
     */
    public static function buildXmlTree(array $routines, string $serverId, string $database): \DOMDocument
    {
        $dom = new \DOMDocument('1.0', 'utf-8');

        $root = $dom->createElement('tree');

        foreach ($routines as $routine) {
            $icon = Config::getIcon('Function');

            $tree = $dom->createElement('tree');
            $tree->setAttribute('text', (string)$routine->Signature);
            $tree->setAttribute('action', 'redirect.php?' . http_build_query([
                'action' => 'properties',
                'database' => $database,
                'function' => (string)$routine->Signature,
                'function_oid' => $routine->Oid,
                'schema' => $routine->Signature->Schema,
                'server' => $serverId,
                'subject' => 'function',
            ]));
            $tree->setAttribute('icon', $icon);
            $tree->setAttribute('openicon', $icon);

            // Like the legacy Misc::printTreeXML(), which left out an empty tooltip.
            if ($routine->Comment !== '') {
                $tree->setAttribute('tooltip', $routine->Comment);
            }

            $root->appendChild($tree);
        }

        if (empty($routines)) {
            // Same node as the legacy Misc::printTreeXML(): clicking it reloads the parent node.
            $tree = $dom->createElement('tree');
            $tree->setAttribute('text', _('No objects found.'));
            $tree->setAttribute('onaction', 'tree.getSelected().getParent().reload()');
            $tree->setAttribute('icon', Config::getIcon('ObjectNotFound'));
            $root->appendChild($tree);
        }

        $dom->appendChild($root);

        return $dom;
    }
}
