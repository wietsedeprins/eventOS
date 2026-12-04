<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Policies;

use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Invitation;

final class InvitationPolicy
{
    use ChecksMembership;

    public function delete(User $user, Invitation $invitation): bool
    {
        return $this->membershipFor($user, $invitation->organization_id)?->hasPermission(Permissions::MEMBERS_INVITE) ?? false;
    }
}
