<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Policies;

use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;

final class OrganizationPolicy
{
    use ChecksMembership;

    public function view(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::ORGANIZATION_VIEW);
    }

    public function update(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::ORGANIZATION_UPDATE);
    }

    public function viewRoles(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::ROLES_VIEW);
    }

    public function viewSubscription(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::SUBSCRIPTION_VIEW);
    }

    public function viewFinance(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::FINANCE_VIEW);
    }

    public function viewAuditLog(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::AUDIT_VIEW);
    }

    public function viewMembers(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::MEMBERS_VIEW);
    }

    public function invite(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::MEMBERS_INVITE);
    }
}
