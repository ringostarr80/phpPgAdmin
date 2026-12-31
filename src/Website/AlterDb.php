<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use PhpPgAdmin\{Config, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;
use PhpPgAdmin\WebsiteComponents\FormVersion;

final class AlterDb extends Website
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
        $body = parent::buildHtmlBody($dom);

        $body->appendChild(WebsiteComponents::buildTopBar($dom));
        $body->appendChild(WebsiteComponents::buildTrail($dom, [TrailSubject::Server]));

        $database = RequestParameter::getString('database') ?? '';
        $serverId = RequestParameter::getString('server') ?? '';

        $serverSession = Logins::serverSession($serverId, Config::getServers());

        $h2 = $dom->createElement('h2', _('Alter'));
        $aHelp = WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => 'pg.database.alter',
                'server' => $serverId,
            ],
        );
        $h2->appendChild($aHelp);
        $body->appendChild($h2);

        if ($this->message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $this->message));
        }

        // After a failed alter, the fields keep what was entered, but only with the version that it was posted with.
        // Next to the current version, it would undo with the next post what somebody else changed.
        $entered = FormVersion::isPosted()
            ? [
                'comment' => RequestParameter::getText('dbcomment'),
                'name' => RequestParameter::getPostedString('newname'),
                'owner' => RequestParameter::getDecodedString('owner'),
            ]
            : [];

        // Posts to the URL of the page, which tells the database. A field can lose characters of the name.
        $form = $dom->createElement('form');
        $form->setAttribute('method', 'post');

        $table = $dom->createElement('table');
        $tBody = $dom->createElement('tbody');

        $trName = $dom->createElement('tr');
        $thName = $dom->createElement('th');
        $thName->setAttribute('class', 'data left required');
        $nameLabel = $dom->createElement('label', _('Name'));
        $nameLabel->setAttribute('for', 'newname');
        $thName->appendChild($nameLabel);
        $tdName = $dom->createElement('td');
        $tdName->setAttribute('class', 'data1');
        $inputName = $dom->createElement('input');
        $inputName->setAttribute('type', 'text');
        $inputName->setAttribute('name', 'newname');
        $inputName->setAttribute('id', 'newname');
        $inputName->setAttribute('size', '32');
        $inputName->setAttribute('maxlength', '63');
        $inputName->setAttribute('value', $entered['name'] ?? $database);
        $tdName->appendChild($inputName);
        $trName->appendChild($thName);
        $trName->appendChild($tdName);

        $trOwner = $dom->createElement('tr');
        $thOwner = $dom->createElement('th');
        $thOwner->setAttribute('class', 'data left required');
        $ownerLabel = $dom->createElement('label', _('Owner'));
        $ownerLabel->setAttribute('for', 'owner');
        $thOwner->appendChild($ownerLabel);
        $tdOwner = $dom->createElement('td');
        $tdOwner->setAttribute('class', 'data1');
        $selectOwner = $dom->createElement('select');
        $selectOwner->setAttribute('name', 'owner');
        $selectOwner->setAttribute('id', 'owner');
        $db = PhpPgAdminConnection::createFromServerSession($serverSession);
        $stored = is_null($db)
            ? null
            : self::readStoredValues($db, $database);
        $selectedOwner = $entered['owner'] ?? $stored['owner'] ?? null;
        // Any role can own a database, also one that cannot log in.
        $roleNames = $db?->getRoleNames() ?? [];

        // The entered owner can be gone by now. A select without it selects the first role, and the next post would
        // take that.
        if (!is_null($selectedOwner) && !in_array($selectedOwner, $roleNames, true)) {
            array_unshift($roleNames, $selectedOwner);
        }

        foreach ($roleNames as $roleName) {
            $optionOwner = $dom->createElement('option');
            $optionOwner->appendChild($dom->createTextNode($roleName));
            // Encoded, as an attribute can lose characters of the name.
            $optionOwner->setAttribute('value', rawurlencode($roleName));

            if ($selectedOwner === $roleName) {
                $optionOwner->setAttribute('selected', 'selected');
            }

            $selectOwner->appendChild($optionOwner);
        }

        $tdOwner->appendChild($selectOwner);
        $trOwner->appendChild($thOwner);
        $trOwner->appendChild($tdOwner);

        $trComment = $dom->createElement('tr');
        $thComment = $dom->createElement('th');
        $thComment->setAttribute('class', 'data left');
        $commentLabel = $dom->createElement('label', _('Comment'));
        $commentLabel->setAttribute('for', 'dbcomment');
        $thComment->appendChild($commentLabel);
        $tdComment = $dom->createElement('td');
        $tdComment->setAttribute('class', 'data1');
        $textareaComment = WebsiteComponents::buildTextarea($dom, $entered['comment'] ?? $stored['comment'] ?? '');
        $textareaComment->setAttribute('name', 'dbcomment');
        $textareaComment->setAttribute('id', 'dbcomment');
        $textareaComment->setAttribute('rows', '3');
        $textareaComment->setAttribute('cols', '32');
        $tdComment->appendChild($textareaComment);
        $trComment->appendChild($thComment);
        $trComment->appendChild($tdComment);

        $tBody->appendChild($trName);
        $tBody->appendChild($trOwner);
        $tBody->appendChild($trComment);
        $table->appendChild($tBody);

        $form->appendChild($table);

        $inputServer = $dom->createElement('input');
        $inputServer->setAttribute('type', 'hidden');
        $inputServer->setAttribute('name', 'server');
        $inputServer->setAttribute('value', $serverId);
        $form->appendChild($inputServer);

        // Also while the database is missing. Somebody can bring it back, and the next post then needs the version from
        // when the form was opened.
        $form->appendChild(FormVersion::buildField($dom, FormVersion::of($stored)));

        $inputSubmit = $dom->createElement('input');
        $inputSubmit->setAttribute('type', 'submit');
        $inputSubmit->setAttribute('value', _('Alter'));
        $form->appendChild($inputSubmit);

        $inputCancel = $dom->createElement('a', _('Cancel'));
        $inputCancel->setAttribute('class', 'button');
        $cancelUrl = 'all_db.php';
        $cancelUrlParams = [
            'server' => $serverId,
            'subject' => 'server',
        ];
        $inputCancel->setAttribute('href', $cancelUrl . '?' . http_build_query($cancelUrlParams));
        $form->appendChild($dom->createEntityReference('nbsp'));
        $form->appendChild($inputCancel);

        $body->appendChild($form);

        return $body;
    }

    #[\Override]
    protected function title(): string
    {
        return _('Databases');
    }

    /**
     * Leaves leading to the next page to the constructor, whose die would end the tests.
     *
     * @return ?string The page to lead to, or null to show this page again.
     */
    private function handlePostRequest(): ?string
    {
        $serverId = RequestParameter::getString('server') ?? '';

        $database = RequestParameter::getString('database') ?? '';

        if ($database === '') {
            $this->message = _('Database alter failed.');

            return null;
        }

        $serverSession = Logins::serverSession($serverId, Config::getServers());
        $db = PhpPgAdminConnection::createFromServerSession($serverSession);

        if (is_null($db)) {
            return null;
        }

        $stored = self::readStoredValues($db, $database);
        // Without the database there is nothing to compare, and the alter fails with the error of PostgreSQL.
        $refusal = is_null($stored)
            ? null
            : FormVersion::refusal(FormVersion::of($stored));

        if (!is_null($refusal)) {
            $this->message = _('Database alter failed.') . ' - ' . $refusal;

            return null;
        }

        $newName = RequestParameter::getEditedString('newname', $database);

        if (is_null($newName)) {
            $this->message = _('Database alter failed.');

            return null;
        }

        try {
            $db->alterDatabase(
                dbName: $database,
                newName: $newName,
                newOwner: RequestParameter::getDecodedString('owner'),
                comment: RequestParameter::getText('dbcomment'),
            );

            $redirectUrl = 'all_db.php';
            $redirectUrlParams = [
                'server' => $serverId,
                'subject' => 'server',
            ];

            return $redirectUrl . '?' . http_build_query($redirectUrlParams);
        } catch (\PDOException $e) {
            $this->message = _('Database alter failed.') . ' - ' . $e->getMessage();
        }

        return null;
    }

    /**
     * What the form shows of the database besides its name, which the URL tells. The form and its version take the
     * values from the same read, so the version always belongs to the shown ones.
     *
     * @return ?array{comment: string, owner: string} Null for a database that does not exist.
     */
    private static function readStoredValues(PhpPgAdminConnection $db, string $database): ?array
    {
        $owner = $db->getDatabaseOwner($database);

        return is_null($owner)
            ? null
            : ['comment' => $db->getDatabaseComment($database), 'owner' => $owner];
    }
}
