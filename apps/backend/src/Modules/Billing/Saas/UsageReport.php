<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Saas;

use EventOS\Modules\Billing\Models\UsageDay;

/** Daily usage series of one customer, for the portal and the Platform Admin. */
final class UsageReport
{
    public function __construct(private readonly UsageMeter $meter) {}

    /** @return array<string, mixed> */
    public function build(int $organizationId, int $days): array
    {
        $from = now('UTC')->startOfDay()->subDays($days);
        $rows = UsageDay::acrossTenants()->where('organization_id', $organizationId)
            ->where('day', '>=', $from->toDateString())->orderBy('day')->get()->keyBy(fn (UsageDay $d) => $d->day->toDateString());

        $series = [];
        for ($day = $from->copy(); $day->lt(now('UTC')->startOfDay()); $day->addDay()) {
            $row = $rows[$day->toDateString()] ?? null;
            $series[] = [
                'day' => $day->toDateString(),
                'recorded' => $row !== null,
                'members' => $row?->members,
                'events' => $row?->events,
                'events_live' => $row?->events_live,
                'terminals' => $row?->terminals,
                'sales_count' => $row?->sales_count ?? 0,
                'sales_volume' => $row?->sales_volume ?? 0,
                'topup_volume' => $row?->topup_volume ?? 0,
                'wallets_created' => $row?->wallets_created ?? 0,
            ];
        }

        $today = $this->meter->activity($organizationId, now('UTC')->startOfDay(), now('UTC')->addSecond());

        return [
            'days' => $days,
            'series' => $series,
            'today' => $today,
            'totals' => [
                'sales_count' => array_sum(array_column($series, 'sales_count')) + $today['sales_count'],
                'sales_volume' => array_sum(array_column($series, 'sales_volume')) + $today['sales_volume'],
                'topup_volume' => array_sum(array_column($series, 'topup_volume')) + $today['topup_volume'],
                'wallets_created' => array_sum(array_column($series, 'wallets_created')) + $today['wallets_created'],
            ],
        ];
    }
}
