<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Enums;

/**
 * Lifecycle of a payment at the provider. created → pending → one final state.
 * A final state never changes again; a provider that reports otherwise is flagged for review.
 */
enum PaymentIntentStatus: string
{
    case Created = 'created';     // stored, not yet registered at the provider
    case Pending = 'pending';     // registered, the visitor can pay
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function isFinal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Cancelled, self::Expired], true);
    }

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Created => $next !== self::Created,
            self::Pending => $next->isFinal(),
            default => false,
        };
    }
}
