<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Policies;

use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;

/**
 * Permission checks always go through the membership bound in the TenantContext,
 * and only if that context belongs to the same user and organization.
 */
trait ChecksMembership
{
    protected function membershipFor(User $user, int $organizationId): ?Membership
    {
        $tenant = app(TenantContext::class);
        $membership = $tenant->has() ? $tenant->membership() : null;

        if ($membership === null
            || $membership->user_id !== $user->id
            || $membership->organization_id !== $organizationId
            || $tenant->id() !== $organizationId) {
            return null;
        }

        return $membership;
    }

    protected function allowsInOrganization(User $user, Organization $organization, string $permission): bool
    {
        return $this->membershipFor($user, $organization->id)?->hasPermission($permission) ?? false;
    }
}
