<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Policies;

use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Membership;

final class MembershipPolicy
{
    use ChecksMembership;

    public function update(User $user, Membership $member): bool
    {
        return $this->membershipFor($user, $member->organization_id)?->hasPermission(Permissions::MEMBERS_UPDATE) ?? false;
    }

    /** Members with members.remove can remove others; everyone can leave. */
    public function delete(User $user, Membership $member): bool
    {
        $own = $this->membershipFor($user, $member->organization_id);

        return $own !== null && ($own->id === $member->id || $own->hasPermission(Permissions::MEMBERS_REMOVE));
    }
}
