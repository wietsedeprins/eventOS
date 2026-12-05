<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Changes the status of the current subscription (e.g. payment overdue, cancellation). Audited. */
final class ChangeSubscriptionStatus
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    public function handle(Organization $organization, SubscriptionStatus $status, ?string $reason, ?User $by): Subscription
    {
        return $this->tenant->runAs($organization, fn () => DB::transaction(function () use ($organization, $status, $reason, $by): Subscription {
            $subscription = Subscription::query()->with('plan')->whereNull('ended_at')->lockForUpdate()->first();

            if ($subscription === null) {
                throw new DomainRuleViolation('no_subscription', 'Deze klant heeft geen lopend abonnement.', 422);
            }

            if (! $subscription->status->canTransitionTo($status)) {
                throw new DomainRuleViolation('invalid_status_transition', "Een abonnement kan niet van {$subscription->status->value} naar {$status->value}.", 422);
            }

            $from = $subscription->status;
            $subscription->forceFill([
                'status' => $status,
                'status_reason' => $reason,
                'status_changed_at' => now(),
            ])->save();

            $this->audit->record('subscription.status_changed', $subscription, [
                'from' => $from->value, 'to' => $status->value, 'reason' => $reason, 'plan' => $subscription->plan->key,
            ], $organization, $by);

            return $subscription;
        }));
    }
}
