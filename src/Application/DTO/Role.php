<?php

declare(strict_types=1);

namespace PhpPgAdmin\Application\DTO;

use PhpPgAdmin\DDD\ValueObjects\Role as ValueObjectRole;
use PhpPgAdmin\DDD\ValueObjects\Role\{Expiry, Memberships};
use PhpPgAdmin\Infrastructure\Http\RequestParameter;

abstract readonly class Role
{
    /**
     * @param array<mixed> $data
     */
    public static function createFromDbArray(array $data): ValueObjectRole
    {
        $requiredFields = [
            'rolname',
            'rolsuper',
            'rolcreatedb',
            'rolcreaterole',
            'rolinherit',
            'rolcanlogin',
            'rolconnlimit',
        ];

        foreach ($requiredFields as $field) {
            if (!isset($data[$field])) {
                throw new \InvalidArgumentException("Missing field '$field' in data for Role value object.");
            }
        }

        if (!is_string($data['rolname'])) {
            throw new \InvalidArgumentException("Type of field 'rolname' is not string.");
        }

        if (!is_bool($data['rolsuper'])) {
            throw new \InvalidArgumentException("Type of field 'rolsuper' is not bool.");
        }

        if (!is_bool($data['rolcreatedb'])) {
            throw new \InvalidArgumentException("Type of field 'rolcreatedb' is not bool.");
        }

        if (!is_bool($data['rolcreaterole'])) {
            throw new \InvalidArgumentException("Type of field 'rolcreaterole' is not bool.");
        }

        if (!is_bool($data['rolinherit'])) {
            throw new \InvalidArgumentException("Type of field 'rolinherit' is not bool.");
        }

        if (!is_bool($data['rolcanlogin'])) {
            throw new \InvalidArgumentException("Type of field 'rolcanlogin' is not bool.");
        }

        if (!is_int($data['rolconnlimit'])) {
            throw new \InvalidArgumentException("Type of field 'rolconnlimit' is not int.");
        }

        $expires = null;

        if (
            isset($data['rolvaliduntil']) &&
            is_string($data['rolvaliduntil']) &&
            $data['rolvaliduntil'] !== 'infinity'
        ) {
            $expires = new Expiry($data['rolvaliduntil']);
        }

        return new ValueObjectRole(
            name: $data['rolname'],
            isSuperuser: $data['rolsuper'],
            canCreateDb: $data['rolcreatedb'],
            canCreateRole: $data['rolcreaterole'],
            canInheritRights: $data['rolinherit'],
            canLogin: $data['rolcanlogin'],
            connectionLimit: $data['rolconnlimit'],
            expires: $expires,
        );
    }

    /**
     * Reads the fields only from the post. A browser posts nothing for an unchecked checkbox, so a value in the query
     * would count as a checked one.
     *
     * @param ?string $name The name of a role that the form cannot rename. Null takes the entered one.
     * @param ?Expiry $storedExpiry The expiry that the form showed. The field shows it only to the minute, so it stays
     *                              as it is when the field was not edited.
     */
    public static function createFromFormRequest(?string $name = null, ?Expiry $storedExpiry = null): ValueObjectRole
    {
        $rolename = $name ?? RequestParameter::getPostedString(ValueObjectRole::FORM_ID_NAME) ?? '';
        $super = RequestParameter::getPostedString('formSuper') ?? '';
        $createDb = RequestParameter::getPostedString('formCreateDB') ?? '';
        $createRole = RequestParameter::getPostedString('formCreateRole') ?? '';
        $inherits = RequestParameter::getPostedString('formInherits') ?? '';
        $canLogin = RequestParameter::getPostedString('formCanLogin') ?? '';
        $connLimit = RequestParameter::getPostedString('formConnLimit') ?? '';
        $expires = RequestParameter::getPostedString('formExpires') ?? '';

        // The checkbox next to the field keeps an expiry that the field cannot show. An entered date replaces it.
        if ($expires === '') {
            $expires = RequestParameter::getPostedString('formKeptExpiry') ?? '';
        }

        $expiry = match ($expires) {
            '' => null,
            $storedExpiry?->toInputValue() => $storedExpiry,
            default => new Expiry($expires),
        };

        return new ValueObjectRole(
            name: $rolename,
            isSuperuser: $super === 'on',
            canCreateDb: $createDb === 'on',
            canCreateRole: $createRole === 'on',
            canInheritRights: $inherits === 'on',
            canLogin: $canLogin === 'on',
            connectionLimit: is_numeric($connLimit) ? intval($connLimit) : -1,
            expires: $expiry,
        );
    }

    /**
     * The roles that were selected in the form. Browsers post nothing for a select in which nothing is selected.
     */
    public static function createMembershipsFromFormRequest(): Memberships
    {
        return new Memberships(
            memberOf: RequestParameter::getDecodedStrings('memberof'),
            members: RequestParameter::getDecodedStrings('members'),
            adminMembers: RequestParameter::getDecodedStrings('adminmembers'),
        );
    }
}
