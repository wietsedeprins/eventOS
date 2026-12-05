<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Saas;

use EventOS\Shared\Saas\Entitlements;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Counts what a customer uses. Read-only aggregate queries over other modules' tables
 * (reporting), always filtered on one organization.
 */
final class UsageMeter
{
    private const INACTIVE_EVENT_STATUSES = ['archived', 'cancelled'];

    /** @return array<string, int> current usage per limit key */
    public function current(int $organizationId): array
    {
        return [
            Entitlements::LIMIT_MEMBERS => $this->members($organizationId),
            Entitlements::LIMIT_EVENTS => $this->events($organizationId),
            Entitlements::LIMIT_TERMINALS => $this->terminals($organizationId),
        ];
    }

    public function count(int $organizationId, string $limit): int
    {
        return match ($limit) {
            Entitlements::LIMIT_MEMBERS => $this->members($organizationId),
            Entitlements::LIMIT_EVENTS => $this->events($organizationId),
            Entitlements::LIMIT_TERMINALS => $this->terminals($organizationId),
        };
    }

    /** Members plus open invitations: an invitation reserves a seat. */
    public function members(int $organizationId): int
    {
        $members = DB::table('organization_user')->where('organization_id', $organizationId)->count();
        $invitations = DB::table('invitations')->where('organization_id', $organizationId)
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->count();

        return $members + $invitations;
    }

    public function activeMembers(int $organizationId): int
    {
        return DB::table('organization_user')->where('organization_id', $organizationId)->count();
    }

    public function events(int $organizationId): int
    {
        return DB::table('events')->where('organization_id', $organizationId)->whereNull('deleted_at')
            ->whereNotIn('status', self::INACTIVE_EVENT_STATUSES)->count();
    }

    public function liveEvents(int $organizationId): int
    {
        return DB::table('events')->where('organization_id', $organizationId)->whereNull('deleted_at')->where('status', 'live')->count();
    }

    public function terminals(int $organizationId): int
    {
        return DB::table('terminals')
            ->join('events', 'events.id', '=', 'terminals.event_id')
            ->where('terminals.organization_id', $organizationId)
            ->where('terminals.status', 'active')
            ->whereNull('events.deleted_at')
            ->whereNotIn('events.status', self::INACTIVE_EVENT_STATUSES)
            ->count();
    }

    /**
     * Activity in [$from, $to).
     *
     * @return array{sales_count: int, sales_volume: int, topup_volume: int, wallets_created: int}
     */
    public function activity(int $organizationId, Carbon $from, Carbon $to): array
    {
        $sales = DB::table('sales')->where('organization_id', $organizationId)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->where('status', '<>', 'cancelled')
            ->selectRaw('count(*) as n, coalesce(sum(amount - refunded_amount), 0) as volume')
            ->first();

        return [
            'sales_count' => (int) $sales->n,
            'sales_volume' => (int) $sales->volume,
            'topup_volume' => (int) DB::table('topups')->where('organization_id', $organizationId)
                ->where('status', 'succeeded')->where('updated_at', '>=', $from)->where('updated_at', '<', $to)->sum('amount'),
            'wallets_created' => DB::table('wallets')->where('organization_id', $organizationId)
                ->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
        ];
    }
}
