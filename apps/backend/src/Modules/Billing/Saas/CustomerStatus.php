<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Saas;

use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;

/**
 * The commercial status of a customer, derived from the organization status and its current
 * subscription. Shown in the Platform Admin; never stored, so it can never drift.
 */
enum CustomerStatus: string
{
    case Onboarding = 'onboarding';
    case Trial = 'trial';
    case Active = 'active';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';
    case Suspended = 'suspended';
    case Closed = 'closed';
    /** No current subscription: no plan limits apply. Flagged so it is never silent. */
    case NoPlan = 'no_plan';

    public static function resolve(OrganizationStatus $organization, ?SubscriptionStatus $subscription): self
    {
        return match (true) {
            $organization === OrganizationStatus::Closed => self::Closed,
            $organization === OrganizationStatus::Suspended => self::Suspended,
            $subscription === SubscriptionStatus::Cancelled => self::Cancelled,
            $subscription === SubscriptionStatus::PastDue => self::PastDue,
            $organization === OrganizationStatus::Pending => self::Onboarding,
            $subscription === null => self::NoPlan,
            $subscription === SubscriptionStatus::Trialing => self::Trial,
            default => self::Active,
        };
    }

    /**
     * The same rule as SQL, for filtering lists. Expects `organizations` and a left-joined
     * current subscription aliased `cs`.
     */
    public static function sqlExpression(): string
    {
        return "CASE
            WHEN organizations.status = 'closed' THEN 'closed'
            WHEN organizations.status = 'suspended' THEN 'suspended'
            WHEN cs.status = 'cancelled' THEN 'cancelled'
            WHEN cs.status = 'past_due' THEN 'past_due'
            WHEN organizations.status = 'pending' THEN 'onboarding'
            WHEN cs.id IS NULL THEN 'no_plan'
            WHEN cs.status = 'trialing' THEN 'trial'
            ELSE 'active' END";
    }

    public function label(): string
    {
        return match ($this) {
            self::Onboarding => 'Onboarding',
            self::Trial => 'Proefperiode',
            self::Active => 'Actief',
            self::PastDue => 'Betaalachterstand',
            self::Cancelled => 'Opgezegd',
            self::Suspended => 'Opgeschort',
            self::Closed => 'Afgesloten',
            self::NoPlan => 'Zonder abonnement',
        };
    }
}
