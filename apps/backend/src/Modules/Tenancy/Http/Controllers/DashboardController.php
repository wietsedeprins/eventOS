<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers;

use EventOS\Modules\Audit\Http\Resources\AuditLogResource;
use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Billing\Http\Resources\SubscriptionResource;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Events\Authorization\EventAccess;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Http\Resources\EventResource;
use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Http\Resources\OrganizationResource;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /organizations/{organization}/dashboard – one request for the organizer home screen.
 * Every block respects the member's permissions: what they may not see is null, not hidden data.
 */
final class DashboardController
{
    public function __invoke(Request $request, Organization $organization, TenantContext $tenant, EventAccess $access): JsonResponse
    {
        Gate::authorize('view', $organization);

        $membership = $tenant->membership();
        $can = fn (string $permission): bool => $membership->hasPermission($permission);

        $events = $access->visibleEvents($membership);
        $countsByStatus = (clone $events)->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $upcoming = (clone $events)
            ->whereIn('status', [EventStatus::Draft->value, EventStatus::Published->value, EventStatus::Live->value])
            ->where('ends_at', '>=', now())
            ->orderBy('starts_at')
            ->limit(5)
            ->get();

        return response()->json(['data' => [
            'organization' => OrganizationResource::make($organization->load('branding'))->resolve($request),
            'membership' => [
                'role' => $membership->role->key,
                'permissions' => $membership->role->permissionKeys(),
            ],
            'stats' => [
                'events_total' => (int) $countsByStatus->sum(),
                'events_by_status' => collect(EventStatus::cases())
                    ->mapWithKeys(fn (EventStatus $s) => [$s->value => (int) ($countsByStatus[$s->value] ?? 0)]),
                'events_upcoming' => (clone $events)->where('starts_at', '>=', now())
                    ->whereIn('status', [EventStatus::Draft->value, EventStatus::Published->value])->count(),
                'members_active' => $can(Permissions::MEMBERS_VIEW)
                    ? Membership::query()->where('status', MembershipStatus::Active->value)->count() : null,
                'invitations_pending' => $can(Permissions::MEMBERS_INVITE)
                    ? Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->count() : null,
            ],
            'upcoming_events' => EventResource::collection($upcoming)->resolve($request),
            'subscription' => $can(Permissions::SUBSCRIPTION_VIEW)
                ? (($s = Subscription::query()->with('plan')->whereNull('ended_at')->first()) ? SubscriptionResource::make($s)->resolve($request) : null)
                : null,
            'recent_activity' => $can(Permissions::AUDIT_VIEW)
                ? AuditLogResource::collection(AuditLog::query()->with('actorUser')->where('organization_id', $organization->id)->orderByDesc('id')->limit(8)->get())->resolve($request)
                : null,
        ]]);
    }
}
