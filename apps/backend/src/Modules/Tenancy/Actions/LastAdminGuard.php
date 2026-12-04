<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Shared\Exceptions\DomainRuleViolation;

/** An organization must always keep at least one active Organisatiebeheerder. */
final class LastAdminGuard
{
    public static function ensureAnotherActiveAdmin(Membership $membership): void
    {
        $otherAdmins = Membership::query()
            ->where('id', '!=', $membership->id)
            ->where('status', MembershipStatus::Active)
            ->whereHas('role', fn ($q) => $q->where('key', SystemRoles::ORGANIZATION_ADMIN))
            ->lockForUpdate()
            ->count();

        if ($otherAdmins === 0) {
            throw new DomainRuleViolation('last_admin', 'De organisatie moet minstens één actieve beheerder behouden.');
        }
    }
}
