<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use PhpPgAdmin\{Config, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Application\DTO\Tablespace as DTOTablespace;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Tablespace;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;
use PhpPgAdmin\WebsiteComponents\FormVersion;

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

        // After a failed alter, the form keeps what was entered, like the legacy page did, also when the tablespace was
        // renamed or dropped after the form was opened. But only with the version that it was posted with. Next to the
        // current version, it would undo with the next post what somebody else changed.
        $entered = FormVersion::isPosted()
            ? [
                'comment' => RequestParameter::getPostedString(Tablespace::FORM_ID_COMMENT),
                'location' => RequestParameter::getPostedString(Tablespace::FORM_ID_LOCATION),
                'name' => RequestParameter::getPostedString(Tablespace::FORM_ID_NAME),
                'owner' => RequestParameter::getDecodedString(Tablespace::FORM_ID_OWNER),
            ]
            : [];
        $enteredName = $entered['name'] ?? '';

        $form->appendChild(
            self::buildCreateOrEditTablespaceTable(
                $dom,
                $serverId,
                // A tablespace needs a name.
                name: trim($enteredName) === '' ? (string)$tablespace?->Name : $enteredName,
                owner: $entered['owner'] ?? (string)$tablespace?->Owner,
                // PostgreSQL cannot move a tablespace, so the posted location only stands in for a missing one.
                location: is_null($tablespace)
                    ? $entered['location'] ?? ''
                    : (string)$tablespace->Location,
                comment: $entered['comment'] ?? (string)$tablespace?->Comment,
                isLocationReadonly: true,
            ),
        );

        // Also while the tablespace is missing. Somebody can bring it back, and the next post then needs the version
        // from when the form was opened.
        $form->appendChild(FormVersion::buildField($dom, FormVersion::of($tablespace)));
        $form->appendChild(self::buildCreateOrEditFormParagraphButtonsTable($dom, $serverId, isAlter: true));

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

        $tablespaceName = RequestParameter::getString('tablespace') ?? '';
        $tablespace = $db->getTablespace($tablespaceName);
        // Without the tablespace there is nothing to compare, and the alter fails with the error of PostgreSQL.
        $refusal = is_null($tablespace)
            ? null
            : FormVersion::refusal(FormVersion::of($tablespace));

        if (!is_null($refusal)) {
            $this->message = _('Tablespace alteration failed.') . ' - ' . $refusal;

            return null;
        }

        try {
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
}
