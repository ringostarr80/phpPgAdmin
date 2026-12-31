<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use PhpPgAdmin\{Config, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Application\DTO\Role as DTORole;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Role;
use PhpPgAdmin\DDD\ValueObjects\Role\Memberships;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;
use PhpPgAdmin\WebsiteComponents\FormVersion;

final class AlterRole extends CreateRole
{
    #[\Override]
    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $body = Website::buildHtmlBody($dom);

        $body->appendChild(WebsiteComponents::buildTopBar($dom));
        $body->appendChild(WebsiteComponents::buildTrail($dom, [TrailSubject::Server, TrailSubject::Role]));

        $serverId = RequestParameter::getString('server') ?? '';
        $rolename = RequestParameter::getString('rolename');

        $h2 = $dom->createElement('h2');
        $h2->appendChild($dom->createTextNode(_('Alter')));
        $helpLink = WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => 'pg.role.alter',
                'server' => $serverId,
            ],
        );
        $h2->appendChild($helpLink);
        $body->appendChild($h2);

        if ($this->message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $this->message));
        }

        // Posts to the URL of the page, which tells the role. A field can lose characters of the name.
        $form = $dom->createElement('form');
        $form->setAttribute('method', 'post');

        $role = null;
        $storedExpiry = null;
        $memberships = null;
        $version = null;

        if (!is_null($rolename)) {
            $serverSession = Logins::serverSession($serverId, Config::getServers());
            $db = PhpPgAdminConnection::createFromServerSession($serverSession);
            $role = $db?->getRole($rolename);
            $storedExpiry = $role?->Expires;
            $memberships = $db?->getMemberships($rolename);
            $version = FormVersion::of([$role, $memberships]);

            // After a failed alter, the form shows what was entered, even if the role is gone. Fields that did not
            // arrive would look like unchecked attributes and deselected memberships.
            if (FormVersion::isPosted()) {
                $role = DTORole::createFromFormRequest(name: $rolename);
                $memberships = DTORole::createMembershipsFromFormRequest();
            }
        }

        // The field only shows the name, the form cannot rename the role.
        $form->appendChild(self::buildCreateOrEditRoleTable(
            $dom,
            $serverId,
            $role,
            $memberships ?? new Memberships(),
            isNameReadonly: true,
            storedExpiry: $storedExpiry,
        ));
        $form->appendChild(self::buildCreateOrEditFormParagraphButtonsTable($dom, $serverId, $role));

        // The last field, as PHP drops those beyond max_input_vars, which the members of a large group can exceed. So a
        // form that arrives with its version arrived with all its fields.
        if (!is_null($version)) {
            $form->appendChild(FormVersion::buildField($dom, $version));
        }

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

        $rolename = RequestParameter::getString('rolename') ?? '';
        $storedRole = $db->getRole($rolename);
        // Without the role there is nothing to compare, and the alter fails with the error of PostgreSQL.
        $refusal = is_null($storedRole)
            ? null
            : FormVersion::refusal(FormVersion::of([$storedRole, $db->getMemberships($rolename)]));

        if (!is_null($refusal)) {
            $this->message = _('Role alter failed.') . ' - ' . $refusal;

            return null;
        }

        $password = RequestParameter::getPostedString(Role::FORM_ID_PASSWORD) ?? '';
        $passwordConfirmation = RequestParameter::getPostedString(Role::FORM_ID_PASSWORD_CONFIRMATION) ?? '';

        if ($password !== '' && $password !== $passwordConfirmation) {
            $this->message = _('Password does not match confirmation.');

            return null;
        }

        try {
            $db->updateRole(
                role: DTORole::createFromFormRequest(name: $rolename, storedExpiry: $storedRole?->Expires),
                password: $password,
                newMemberOf: RequestParameter::getDecodedStrings('memberof'),
                newMembers: RequestParameter::getDecodedStrings('members'),
                newAdminMembers: RequestParameter::getDecodedStrings('adminmembers'),
            );

            $redirectUrl = 'roles.php';
            $redirectUrlParams = [
                'message' => _('Role altered.'),
                'server' => $serverId,
                'subject' => 'server',
            ];

            return $redirectUrl . '?' . http_build_query($redirectUrlParams);
        } catch (\PDOException $e) {
            $this->message = _('Role alter failed.');
            $this->pdoException = $e;
        } catch (\Throwable) {
            $this->message = _('Role alter failed.');
        }

        return null;
    }
}
