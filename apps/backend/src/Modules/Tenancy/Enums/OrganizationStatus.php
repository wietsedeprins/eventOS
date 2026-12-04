<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Enums;

enum OrganizationStatus: string
{
    /** Onboarding (contract, PSP-KYC). Fully usable for setup. */
    case Pending = 'pending';
    case Active = 'active';
    /** Read-only for members (e.g. non-payment, suspected fraud). */
    case Suspended = 'suspended';
    /** Terminated. Members can only see the organization record. */
    case Closed = 'closed';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Active, self::Closed],
            self::Active => [self::Suspended, self::Closed],
            self::Suspended => [self::Active, self::Closed],
            self::Closed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function allowsWrites(): bool
    {
        return $this === self::Pending || $this === self::Active;
    }
}
