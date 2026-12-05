<?php

namespace Tests\Unit;

use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Enums\RoleScope;
use PHPUnit\Framework\TestCase;

class RoleDefinitionTest extends TestCase
{
    public function test_roles_only_reference_known_permissions_of_their_own_scope(): void
    {
        $permissions = Permissions::all();

        foreach (SystemRoles::all() as $key => $role) {
            foreach ($role['permissions'] as $permission) {
                $this->assertArrayHasKey($permission, $permissions, "{$key} references unknown {$permission}");
                $this->assertSame($role['scope'], $permissions[$permission]['scope'], "{$key} mixes scopes with {$permission}");
            }
        }
    }

    public function test_organization_admin_holds_every_organization_permission(): void
    {
        $this->assertEqualsCanonicalizing(
            Permissions::forScope(RoleScope::Organization),
            SystemRoles::all()[SystemRoles::ORGANIZATION_ADMIN]['permissions'],
        );
    }

    public function test_only_the_organization_admin_can_manage_members(): void
    {
        foreach (SystemRoles::all() as $key => $role) {
            foreach ([Permissions::MEMBERS_INVITE, Permissions::MEMBERS_UPDATE, Permissions::MEMBERS_REMOVE, Permissions::ORGANIZATION_UPDATE] as $permission) {
                $this->assertSame($key === SystemRoles::ORGANIZATION_ADMIN, in_array($permission, $role['permissions'], true), "{$key} / {$permission}");
            }
        }
    }

    public function test_staff_has_the_minimum_permissions(): void
    {
        $this->assertSame([Permissions::ORGANIZATION_VIEW], SystemRoles::all()[SystemRoles::STAFF]['permissions']);
        // Event staff work the cash register: sell on their terminals, void their own recent sale and top up, but never refund, block or see finance.
        $this->assertSame([Permissions::EVENT_VIEW, Permissions::EVENT_CATALOG_VIEW, Permissions::EVENT_SALES_CREATE, Permissions::EVENT_SALES_VOID, Permissions::EVENT_WALLETS_TOPUP], SystemRoles::all()[SystemRoles::EVENT_STAFF]['permissions']);
    }
}
