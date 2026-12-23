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
 * Asks whether to drop one or more functions or procedures of a schema, and drops them.
 */
final class DropFunction extends Website
{
    public function __construct()
    {
        parent::__construct();

        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            self::redirectTo($this->handlePostRequest());
        }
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

        $h2 = $this->buildTitle($dom, _('Drop'));
        $h2->appendChild(WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => 'pg.function.drop',
                'server' => $serverId,
            ],
        ));
        $body->appendChild($h2);

        $connection = self::connection();
        $routines = is_null($connection)
            ? []
            : self::routines($connection, self::oids());

        if ($routines === []) {
            $p = $dom->createElement('p');
            $p->appendChild($dom->createTextNode(_('No functions found.')));
            $body->appendChild($p);

            return $body;
        }

        $body->appendChild(self::buildForm($dom, $routines));

        return $body;
    }

    #[\Override]
    protected function title(): string
    {
        return _('Functions');
    }

    /**
     * Drops only what this page asked about. The list posts its checked functions here too, to be asked about first.
     * Leaves leading to the next page to the constructor, whose die would end the tests.
     *
     * @return ?string The page to lead to, or null to show this page.
     */
    private function handlePostRequest(): ?string
    {
        return match (RequestParameter::getString('action')) {
            'confirm_drop' => self::oids() === []
                ? self::leadToListWith(_('You must specify at least one function to drop.'))
                : null,
            'drop' => self::drop(),
            // "--" in the list, which chooses no action.
            default => self::buildListUrl(),
        };
    }

    /**
     * @param non-empty-array<Routine> $routines
     */
    private static function buildForm(\DOMDocument $dom, array $routines): \DOMElement
    {
        $form = $dom->createElement('form');
        $form->setAttribute('method', 'post');

        // Tells the answer to the question from the list, which posts its checked functions to this page too.
        $hiddenFields = [['action', 'drop']];

        foreach ($routines as $routine) {
            $p = $dom->createElement('p');
            $p->appendChild($dom->createTextNode(
                sprintf(_('Are you sure you want to drop the function "%s"?'), $routine->Signature),
            ));
            $form->appendChild($p);

            $hiddenFields[] = ['function_oid[]', (string)$routine->Oid];
        }

        foreach (['database', 'schema', 'server'] as $name) {
            $hiddenFields[] = [$name, RequestParameter::getString($name) ?? ''];
        }

        foreach ($hiddenFields as [$name, $value]) {
            $inputHidden = $dom->createElement('input');
            $inputHidden->setAttribute('type', 'hidden');
            $inputHidden->setAttribute('name', $name);
            $inputHidden->setAttribute('value', $value);
            $form->appendChild($inputHidden);
        }

        $inputCascade = $dom->createElement('input');
        $inputCascade->setAttribute('type', 'checkbox');
        $inputCascade->setAttribute('id', 'cascade');
        $inputCascade->setAttribute('name', 'cascade');
        $labelCascade = $dom->createElement('label');
        $labelCascade->setAttribute('for', 'cascade');
        $labelCascade->appendChild($dom->createTextNode(_('CASCADE')));
        $pCascade = $dom->createElement('p');
        $pCascade->appendChild($inputCascade);
        $pCascade->appendChild($labelCascade);
        $form->appendChild($pCascade);

        $inputSubmit = $dom->createElement('input');
        $inputSubmit->setAttribute('type', 'submit');
        $inputSubmit->setAttribute('value', _('Drop'));
        $aButtonCancel = $dom->createElement('a');
        $aButtonCancel->setAttribute('class', 'button');
        $aButtonCancel->setAttribute('href', self::buildListUrl());
        $aButtonCancel->appendChild($dom->createTextNode(_('Cancel')));
        $form->appendChild($inputSubmit);
        $form->appendChild($dom->createEntityReference('nbsp'));
        $form->appendChild($aButtonCancel);

        return $form;
    }

    private static function buildListUrl(): string
    {
        return 'functions.php?' . http_build_query([
            'database' => RequestParameter::getString('database') ?? '',
            'schema' => RequestParameter::getString('schema') ?? '',
            'server' => RequestParameter::getString('server') ?? '',
            'subject' => 'schema',
        ]);
    }

    private static function connection(): ?PhpPgAdminConnection
    {
        $database = RequestParameter::getString('database') ?? '';

        if ($database === '') {
            return null;
        }

        $serverId = RequestParameter::getString('server') ?? '';

        return PhpPgAdminConnection::createFromServerSession(
            Logins::serverSession($serverId, Config::getServers()),
            $database,
        );
    }

    /**
     * @return ?string The page to lead to, or null to show this page again.
     */
    private static function drop(): ?string
    {
        $connection = self::connection();
        $oids = self::oids();

        if (is_null($connection) || $oids === []) {
            return null;
        }

        $routines = self::routines($connection, $oids);

        // One that is gone since the page asked fails the drop of all of them, like any other error.
        if ($routines === [] || count($routines) < count($oids)) {
            return self::leadToListWith(_('Function drop failed.'));
        }

        try {
            $connection->dropRoutines($routines, cascade: !is_null(RequestParameter::getString('cascade')));
        } catch (\PDOException $e) {
            return self::leadToListWith(_('Function drop failed.') . ' - ' . $e->getMessage());
        }

        Session::requestBrowserReload();

        // Like the legacy list did for the checked functions.
        $namesEach = count($routines) > 1;

        return self::leadToListWith(implode("\n", array_map(
            static fn (Routine $routine): string => ($namesEach ? "{$routine->Signature}: " : '')
                . _('Function dropped.'),
            $routines,
        )));
    }

    /**
     * @param string $message What the list says above the functions.
     * @return string The URL of the list.
     */
    private static function leadToListWith(string $message): string
    {
        // One line for each function, or an error with all that depends on them, can be too long for the URL.
        Session::storeMessage($message);

        return self::buildListUrl();
    }

    /**
     * One from the links of a function, or several from the list or the form of this page.
     *
     * @return array<int>
     */
    private static function oids(): array
    {
        $oids = RequestParameter::getArray('function_oid') ?? [RequestParameter::getString('function_oid')];

        return array_unique(array_filter(
            array_map(static fn (mixed $oid): int|false => filter_var($oid, FILTER_VALIDATE_INT), $oids),
            is_int(...),
        ));
    }

    /**
     * Those that exist, with the names that PostgreSQL knows them by.
     *
     * @param array<int> $oids
     * @return array<Routine>
     */
    private static function routines(PhpPgAdminConnection $connection, array $oids): array
    {
        return array_filter(array_map($connection->getRoutine(...), $oids));
    }
}
