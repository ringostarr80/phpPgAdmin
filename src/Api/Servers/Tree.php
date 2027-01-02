<?php

declare(strict_types=1);

namespace PhpPgAdmin\Api\Servers;

use PhpPgAdmin\{Config, Session};
use PhpPgAdmin\Api\XmlText;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;

final class Tree
{
    public function __construct()
    {
        Session::start();
    }

    public function outputXmlTree(): void
    {
        $logins = isset($_SESSION['webdbLogin']) && is_array($_SESSION['webdbLogin'])
            ? $_SESSION['webdbLogin']
            : [];

        $serverIdParam = RequestParameter::getString('server');
        $serverSession = !is_null($serverIdParam)
            ? Logins::serverSession($serverIdParam, Config::getServers())
            : null;
        $dbConnection = PhpPgAdminConnection::createFromServerSession($serverSession);

        if (!is_null($serverSession) && !is_null($dbConnection)) {
            $dom = self::buildDatabasesTree($dbConnection->getDatabases(), $serverSession->id());
        } else {
            $dom = self::createDocument();
            $root = $dom->createElement('tree');
            $configuredServers = Config::getServers();

            foreach ($configuredServers as $configuredServer) {
                $tree = $dom->createElement('tree');
                $tree->setAttribute('text', (string)$configuredServer->Name);
                $serverId = $configuredServer->id();
                $actionUrlParams = [
                    'server' => $serverId,
                    'subject' => 'server',
                ];
                $actionUrl = 'redirect.php?' . http_build_query($actionUrlParams);
                $tree->setAttribute('action', $actionUrl);

                $username = '';

                if (
                    isset($logins[$serverId]) &&
                    is_array($logins[$serverId]) &&
                    isset($logins[$serverId]['username']) &&
                    is_string($logins[$serverId]['username'])
                ) {
                    $username = $logins[$serverId]['username'];

                    $srcUrlParams = [
                        'server' => $serverId,
                    ];
                    $srcUrl = 'servers-tree.php?' . http_build_query($srcUrlParams);
                    $tree->setAttribute('src', $srcUrl);
                }

                $iconName = $username !== ''
                    ? 'Server'
                    : 'DisconnectedServer';
                $tree->setAttribute('icon', Config::getIcon($iconName));
                $tree->setAttribute('openicon', Config::getIcon($iconName));
                $tree->setAttribute('tooltip', $serverId);
                $root->appendChild($tree);
            }

            $dom->appendChild($root);
        }

        header('Content-Type: text/xml');
        echo $dom->saveXML();
    }

    /**
     * @param array<array{'datname': string, 'datcomment': string}> $databases
     * @param string $serverId The server of the databases, which their pages need.
     */
    public static function buildDatabasesTree(array $databases, string $serverId): \DOMDocument
    {
        $dom = self::createDocument();

        $root = $dom->createElement('tree');

        foreach ($databases as $database) {
            $icon = Config::getIcon('Database');
            $urlParams = [
                'database' => $database['datname'],
                'server' => $serverId,
                'subject' => 'database',
            ];

            $tree = $dom->createElement('tree');
            $tree->setAttribute('text', XmlText::replaceForbidden($database['datname']));
            $tree->setAttribute('action', 'redirect.php?' . http_build_query($urlParams));
            // The node of the database loads its own nodes from the page of the database.
            $tree->setAttribute('src', 'database.php?' . http_build_query([...$urlParams, 'action' => 'tree']));
            $tree->setAttribute('icon', $icon);
            $tree->setAttribute('openicon', $icon);
            $tree->setAttribute('tooltip', XmlText::replaceForbidden($database['datcomment']));
            $root->appendChild($tree);
        }

        $dom->appendChild($root);

        return $dom;
    }

    private static function createDocument(): \DOMDocument
    {
        $dom = new \DOMDocument('1.0', 'utf-8');
        $dom->formatOutput = true;

        return $dom;
    }
}
