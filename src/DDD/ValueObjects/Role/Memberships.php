<?php

declare(strict_types=1);

namespace PhpPgAdmin\DDD\ValueObjects\Role;

/**
 * The names of the roles that a role belongs to, and of those that belong to it.
 *
 * @property-read array<string> $AdminMembers
 * @property-read array<string> $MemberOf
 * @property-read array<string> $Members
 */
final readonly class Memberships
{
    /**
     * @param array<string> $memberOf The roles that the role belongs to.
     * @param array<string> $members The roles that belong to it without the admin option.
     * @param array<string> $adminMembers The roles that belong to it with the admin option.
     */
    public function __construct(
        private array $memberOf = [],
        private array $members = [],
        private array $adminMembers = [],
    ) {
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'AdminMembers' => $this->adminMembers,
            'MemberOf' => $this->memberOf,
            'Members' => $this->members,
            default => throw new \InvalidArgumentException("Property '$name' does not exist."),
        };
    }
}
