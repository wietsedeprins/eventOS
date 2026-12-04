<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Events;

use EventOS\Modules\Tenancy\Models\Organization;

/** Dispatched inside the creating transaction; listeners run synchronously. */
final class OrganizationCreated
{
    public function __construct(public readonly Organization $organization) {}
}
