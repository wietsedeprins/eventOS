<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    /** Payment overdue: everything keeps working (grace), the customer is flagged. */
    case PastDue = 'past_due';
    /** Cancelled: no module is available any more; data stays readable. */
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Trialing => [self::Active, self::PastDue, self::Cancelled],
            self::Active => [self::PastDue, self::Cancelled],
            self::PastDue => [self::Active, self::Cancelled],
            self::Cancelled => [self::Active],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }
}
