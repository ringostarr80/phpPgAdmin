<?php

declare(strict_types=1);

namespace Tests\Unit\DDD\ValueObjects\Role;

use PhpPgAdmin\DDD\ValueObjects\Role\Memberships;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Memberships::class)]
final class MembershipsTest extends TestCase
{
    public function testProperties(): void
    {
        $memberships = new Memberships(
            memberOf: ['auditors'],
            members: ['alice', 'bob'],
            adminMembers: ['carol'],
        );

        self::assertSame(['auditors'], $memberships->MemberOf);
        self::assertSame(['alice', 'bob'], $memberships->Members);
        self::assertSame(['carol'], $memberships->AdminMembers);
    }

    public function testARoleCanHaveNoMemberships(): void
    {
        $memberships = new Memberships();

        self::assertSame([], $memberships->MemberOf);
        self::assertSame([], $memberships->Members);
        self::assertSame([], $memberships->AdminMembers);
    }

    public function testUnknownPropertyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Memberships())->__get('Owner');
    }
}
