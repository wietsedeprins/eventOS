<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Console;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ends trials that ran out: a free plan becomes active, a paid plan becomes past_due until
 * the Platform Admin confirms payment (no automatic charge). Scheduled daily; idempotent.
 */
final class ExpireTrialsCommand extends Command
{
    protected $signature = 'eventos:billing:expire-trials';

    protected $description = 'End subscriptions whose trial period is over';

    public function handle(AuditLogger $audit): int
    {
        $expired = 0;

        Subscription::acrossTenants()->with(['plan', 'organization'])
            ->whereNull('ended_at')
            ->where('status', SubscriptionStatus::Trialing->value)
            ->where('trial_ends_at', '<=', now())
            ->orderBy('id')
            ->each(function (Subscription $subscription) use ($audit, &$expired): void {
                DB::transaction(function () use ($subscription, $audit, &$expired): void {
                    $locked = Subscription::acrossTenants()->lockForUpdate()->find($subscription->id);
                    if ($locked === null || $locked->status !== SubscriptionStatus::Trialing) {
                        return;
                    }

                    $to = $subscription->plan->price_monthly > 0 ? SubscriptionStatus::PastDue : SubscriptionStatus::Active;
                    $locked->forceFill(['status' => $to, 'status_reason' => 'Proefperiode afgelopen', 'status_changed_at' => now()])->save();
                    $audit->record('subscription.trial_ended', $locked, ['to' => $to->value, 'plan' => $subscription->plan->key], $subscription->organization);
                    $expired++;
                });
            });

        $this->info("Trials ended: {$expired}");

        return self::SUCCESS;
    }
}
