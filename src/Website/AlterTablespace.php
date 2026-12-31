<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use PhpPgAdmin\{Config, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Application\DTO\Tablespace as DTOTablespace;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Tablespace;
use PhpPgAdmin\DDD\ValueObjects\Tablespace\{Comment, Name, Owner};
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;

final class AlterTablespace extends CreateTablespace
{
    #[\Override]
    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $body = Website::buildHtmlBody($dom);

        $body->appendChild(WebsiteComponents::buildTopBar($dom));
        $body->appendChild(WebsiteComponents::buildTrail($dom, [TrailSubject::Server, TrailSubject::Tablespace]));

        $serverId = RequestParameter::getString('server') ?? '';
        $tablespaceName = RequestParameter::getString('tablespace');

        $h2 = $dom->createElement('h2');
        $h2->appendChild($dom->createTextNode(_('Alter')));
        $helpLink = WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => 'pg.tablespace.alter',
                'server' => $serverId,
            ],
        );
        $h2->appendChild($helpLink);
        $body->appendChild($h2);

        if ($this->message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $this->message));
        }

        // Posts to the URL of the page, which tells the tablespace. A field can lose characters of the name.
        $form = $dom->createElement('form');
        $form->setAttribute('method', 'post');

        $tablespace = null;

        if (!is_null($tablespaceName)) {
            $serverSession = Logins::serverSession($serverId, Config::getServers());
            $db = PhpPgAdminConnection::createFromServerSession($serverSession);
            $tablespace = $db?->getTablespace($tablespaceName);
        }

        if (!is_null($tablespace)) {
            $tablespace = self::withEnteredValues($tablespace);
        }

        // PostgreSQL cannot move a tablespace.
        $form->appendChild(
            self::buildCreateOrEditTablespaceTable(
                $dom,
                $serverId,
                name: (string)$tablespace?->Name,
                owner: (string)$tablespace?->Owner,
                location: (string)$tablespace?->Location,
                comment: (string)$tablespace?->Comment,
                isLocationReadonly: true,
            ),
        );
        $form->appendChild(self::buildCreateOrEditFormParagraphButtonsTable($dom, $serverId, $tablespace));

        $body->append($form);

        return $body;
    }

    /**
     * The constructor inherited from the create page runs it in place of the create.
     *
     * @return ?string The page to lead to, or null to show this page again.
     */
    #[\Override]
    protected function handlePostRequest(): ?string
    {
        $urlAfterCancel = self::buildUrlAfterCancel();

        if (!is_null($urlAfterCancel)) {
            return $urlAfterCancel;
        }

        $serverId = RequestParameter::getString('server') ?? '';
        $serverSession = Logins::serverSession($serverId, Config::getServers());

        $db = PhpPgAdminConnection::createFromServerSession($serverSession);

        if (is_null($db)) {
            return null;
        }

        try {
            $tablespaceName = RequestParameter::getString('tablespace') ?? '';
            $tablespaceFromForm = DTOTablespace::createFromFormRequest(shownName: $tablespaceName);
            $db->updateTablespace($tablespaceFromForm, $tablespaceName);

            $redirectUrl = 'tablespaces.php';
            $redirectUrlParams = [
                'message' => _('Tablespace altered.'),
                'server' => $serverId,
                'subject' => 'server',
            ];

            return $redirectUrl . '?' . http_build_query($redirectUrlParams);
        } catch (\PDOException $e) {
            $this->message = _('Tablespace alteration failed.');
            $this->pdoException = $e;
        } catch (\Throwable) {
            $this->message = _('Tablespace alteration failed.');
        }

        return null;
    }

    /**
     * After a failed alter, the form keeps the values that were entered, like the legacy page did. PostgreSQL cannot
     * move a tablespace, so the location stays the loaded one.
     */
    private static function withEnteredValues(Tablespace $loaded): Tablespace
    {
        $enteredName = RequestParameter::getPostedString(Tablespace::FORM_ID_NAME) ?? '';
        $enteredOwner = RequestParameter::getDecodedString(Tablespace::FORM_ID_OWNER) ?? (string)$loaded->Owner;
        $enteredComment = RequestParameter::getPostedString(Tablespace::FORM_ID_COMMENT) ?? (string)$loaded->Comment;

        return new Tablespace(
            // A tablespace needs a name.
            name: trim($enteredName) === '' ? $loaded->Name : new Name($enteredName),
            owner: new Owner($enteredOwner),
            location: $loaded->Location,
            comment: new Comment($enteredComment),
        );
    }
}
