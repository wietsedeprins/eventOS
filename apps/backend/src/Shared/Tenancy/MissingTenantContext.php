<?php

declare(strict_types=1);

namespace EventOS\Shared\Tenancy;

use RuntimeException;

/**
 * Thrown when tenant-scoped data is queried without a tenant context.
 * This is a programming error, never a user error: it must fail loudly.
 */
final class MissingTenantContext extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A tenant-scoped model was queried without a tenant context.');
    }
}
