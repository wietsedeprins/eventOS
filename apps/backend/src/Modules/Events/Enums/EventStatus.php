<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Enums;

enum EventStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Live = 'live';
    case Closed = 'closed';
    case Cancelled = 'cancelled';
    case Archived = 'archived';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Published, self::Cancelled, self::Archived],
            self::Published => [self::Draft, self::Live, self::Cancelled],
            self::Live => [self::Closed],
            self::Closed => [self::Archived],
            self::Cancelled => [self::Archived],
            self::Archived => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Published, self::Live], true);
    }
}
