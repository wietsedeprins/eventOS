<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Authorization;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Events\Models\EventUser;
use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Policies\ChecksMembership;
use Illuminate\Database\Eloquent\Builder;

/**
 * Event-level authorization:
 *  - organization role with events.manage_all → every event permission on every event;
 *  - organization role with events.view_all  → view permissions on every event;
 *  - otherwise the event role of the user's assignment (event_users) decides.
 */
final class EventAccess
{
    use ChecksMembership;

    private const VIEW_PERMISSIONS = [Permissions::EVENT_VIEW, Permissions::EVENT_MEMBERS_VIEW];

    public function allows(User $user, Event $event, string $permission): bool
    {
        $membership = $this->membershipFor($user, $event->organization_id);

        if ($membership === null || ! $membership->isActive()) {
            return false;
        }

        if ($membership->hasPermission(Permissions::EVENTS_MANAGE_ALL)) {
            return true;
        }

        if (in_array($permission, self::VIEW_PERMISSIONS, true) && $membership->hasPermission(Permissions::EVENTS_VIEW_ALL)) {
            return true;
        }

        $assignment = EventUser::query()
            ->with('role')
            ->where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->first();

        return $assignment?->role->grants($permission) ?? false;
    }

    /**
     * Would $user hold $permission on $event? Evaluates another member's rights (e.g. before
     * assigning them to a terminal) from the database. Never use it to authorize the current
     * request: that always goes through allows() and the membership bound in the TenantContext.
     */
    public function memberHolds(User $user, Event $event, string $permission): bool
    {
        $membership = Membership::query()->with('role')
            ->where('organization_id', $event->organization_id)
            ->where('user_id', $user->id)
            ->first();

        if ($membership === null || ! $membership->isActive()) {
            return false;
        }
        if ($membership->hasPermission(Permissions::EVENTS_MANAGE_ALL)) {
            return true;
        }

        $assignment = EventUser::query()->with('role')->where('event_id', $event->id)->where('user_id', $user->id)->first();

        return $assignment?->role->grants($permission) ?? false;
    }

    /** @return Builder<Event> Events visible to the member (already tenant-scoped). */
    public function visibleEvents(Membership $membership): Builder
    {
        $query = Event::query();

        if ($membership->hasPermission(Permissions::EVENTS_VIEW_ALL) || $membership->hasPermission(Permissions::EVENTS_MANAGE_ALL)) {
            return $query;
        }

        return $query->whereIn('id', EventUser::query()->select('event_id')->where('user_id', $membership->user_id));
    }
}
