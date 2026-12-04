<?php

declare(strict_types=1);

namespace EventOS\Modules\Platform\Http\Controllers\Admin;

use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /admin/stats – platform-wide figures. Cross-tenant by design (Platform Admin boundary):
 * only aggregates, never individual tenant records.
 */
final class AdminStatsController
{
    private const WEEKS = 12;

    public function __invoke(): JsonResponse
    {
        $byStatus = fn (string $table, array $cases) => (fn ($counts) => collect($cases)
            ->mapWithKeys(fn ($case) => [$case->value => (int) ($counts[$case->value] ?? 0)]))(
                DB::table($table)->when($table === 'events', fn ($q) => $q->whereNull('deleted_at'))
                    ->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status'),
            );

        $organizations = $byStatus('organizations', OrganizationStatus::cases());
        $users = $byStatus('users', UserStatus::cases());
        $events = $byStatus('events', EventStatus::cases());

        $plans = Subscription::acrossTenants()
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->whereNull('subscriptions.ended_at')
            ->selectRaw('plans.key, plans.name, plans.price_monthly, count(*) as aggregate')
            ->groupBy('plans.key', 'plans.name', 'plans.price_monthly')
            ->orderBy('plans.price_monthly')
            ->get()
            ->map(fn ($row) => ['key' => $row->key, 'name' => $row->name, 'count' => (int) $row->aggregate]);

        $mrr = (int) Subscription::acrossTenants()
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->join('organizations', 'organizations.id', '=', 'subscriptions.organization_id')
            ->whereNull('subscriptions.ended_at')
            ->where('subscriptions.status', 'active')
            ->where('organizations.status', OrganizationStatus::Active->value)
            ->sum('plans.price_monthly');

        return response()->json(['data' => [
            'organizations' => ['total' => $organizations->sum(), 'by_status' => $organizations],
            'users' => [
                'total' => $users->sum(),
                'by_status' => $users,
                'platform_admins' => User::query()->where('is_platform_admin', true)->count(),
                'active_last_30_days' => User::query()->where('last_login_at', '>=', now()->subDays(30))->count(),
            ],
            'events' => [
                'total' => $events->sum(),
                'by_status' => $events,
                'upcoming' => Event::acrossTenants()->where('starts_at', '>=', now())
                    ->whereIn('status', [EventStatus::Published->value, EventStatus::Draft->value])->count(),
            ],
            'subscriptions' => ['by_plan' => $plans, 'mrr' => ['amount' => $mrr, 'currency' => 'EUR']],
            'growth' => $this->weeklyGrowth(),
        ]]);
    }

    /** New organizations and users per ISO week, oldest first. */
    private function weeklyGrowth(): array
    {
        $start = now()->startOfWeek()->subWeeks(self::WEEKS - 1);
        $series = fn (string $table) => DB::table($table)
            ->where('created_at', '>=', $start)
            ->pluck('created_at')
            ->countBy(fn ($date) => Carbon::parse($date)->startOfWeek()->toDateString());

        $organizations = $series('organizations');
        $users = $series('users');

        return collect(range(0, self::WEEKS - 1))->map(function (int $i) use ($start, $organizations, $users): array {
            $week = $start->copy()->addWeeks($i)->toDateString();

            return ['week' => $week, 'organizations' => $organizations[$week] ?? 0, 'users' => $users[$week] ?? 0];
        })->all();
    }
}
