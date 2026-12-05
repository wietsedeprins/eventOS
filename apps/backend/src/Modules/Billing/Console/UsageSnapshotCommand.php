<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Console;

use EventOS\Modules\Billing\Saas\UsageMeter;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records one usage row per customer for a day (default: yesterday, UTC). Idempotent: running
 * it again for the same day overwrites that day's row. Scheduled daily.
 */
final class UsageSnapshotCommand extends Command
{
    protected $signature = 'eventos:usage:snapshot {--date= : The day (YYYY-MM-DD, UTC); default yesterday}';

    protected $description = 'Record daily usage statistics per customer';

    public function handle(UsageMeter $usage): int
    {
        $day = $this->option('date') !== null
            ? Carbon::createFromFormat('Y-m-d', (string) $this->option('date'), 'UTC')->startOfDay()
            : now('UTC')->subDay()->startOfDay();
        $next = $day->copy()->addDay();

        $count = 0;
        Organization::query()->orderBy('id')->each(function (Organization $organization) use ($usage, $day, $next, &$count): void {
            $activity = $usage->activity($organization->id, $day, $next);
            DB::table('organization_usage_daily')->upsert([[
                'organization_id' => $organization->id,
                'day' => $day->toDateString(),
                'members' => $usage->activeMembers($organization->id),
                'events' => $usage->events($organization->id),
                'events_live' => $usage->liveEvents($organization->id),
                'terminals' => $usage->terminals($organization->id),
                'currency' => $organization->default_currency,
                'created_at' => now(),
                'updated_at' => now(),
            ] + $activity], ['organization_id', 'day'], [
                'members', 'events', 'events_live', 'terminals', 'sales_count', 'sales_volume', 'topup_volume', 'wallets_created', 'currency', 'updated_at',
            ]);
            $count++;
        });

        $this->info("Usage recorded for {$day->toDateString()}: {$count} customers");

        return self::SUCCESS;
    }
}
