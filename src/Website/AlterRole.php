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

        if (!is_null($rolename)) {
            $serverSession = Logins::serverSession($serverId, Config::getServers());
            $db = PhpPgAdminConnection::createFromServerSession($serverSession);
            $role = $db?->getRole($rolename);
            $storedExpiry = $role?->Expires;
            $memberships = $db?->getMemberships($rolename);

            // After a failed alter, the form shows what was entered, even if the role is gone. Without the name, which
            // a browser always posts, the fields did not arrive.
            if (!is_null(RequestParameter::getPostedString(Role::FORM_ID_NAME))) {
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

        // PHP drops all the fields of a form beyond post_max_size, which would look like a form with nothing checked or
        // selected, and take all attributes and memberships from the role. A browser always posts the readonly name.
        if (is_null(RequestParameter::getPostedString(Role::FORM_ID_NAME))) {
            $this->message = _('Role alter failed.') . ' - ' . _(
                'The fields of the form did not arrive. The form may be larger than PHP accepts (post_max_size).',
            );

            return null;
        }

        $password = RequestParameter::getPostedString(Role::FORM_ID_PASSWORD) ?? '';
        $passwordConfirmation = RequestParameter::getPostedString(Role::FORM_ID_PASSWORD_CONFIRMATION) ?? '';

        if ($password !== '' && $password !== $passwordConfirmation) {
            $this->message = _('Password does not match confirmation.');

            return null;
        }

        $serverId = RequestParameter::getString('server') ?? '';
        $serverSession = Logins::serverSession($serverId, Config::getServers());
        $db = PhpPgAdminConnection::createFromServerSession($serverSession);

        if (is_null($db)) {
            return null;
        }

        try {
            $rolename = RequestParameter::getString('rolename') ?? '';
            $storedRole = $db->getRole($rolename);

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
