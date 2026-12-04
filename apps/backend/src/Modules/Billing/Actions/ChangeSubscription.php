<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Ends the current subscription (if any) and starts a new one: history is preserved. */
final class ChangeSubscription
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    public function handle(Organization $organization, Plan $plan, ?SubscriptionStatus $status = null): Subscription
    {
        return $this->tenant->runAs($organization, fn () => DB::transaction(function () use ($organization, $plan, $status): Subscription {
            $current = Subscription::query()->with('plan')->whereNull('ended_at')->lockForUpdate()->first();

            if ($current !== null) {
                $current->forceFill(['ended_at' => now()])->save();
            }

            $status ??= $plan->trial_days > 0 ? SubscriptionStatus::Trialing : SubscriptionStatus::Active;

            $subscription = Subscription::query()->create([
                'plan_id' => $plan->id,
                'status' => $status,
                'trial_ends_at' => $status === SubscriptionStatus::Trialing ? now()->addDays(max(1, $plan->trial_days)) : null,
                'started_at' => now(),
            ]);

            $this->audit->record('subscription.changed', $subscription, [
                'from_plan' => $current?->plan->key,
                'to_plan' => $plan->key,
                'status' => $status->value,
            ], $organization);

            return $subscription;
        }));
    }
}
