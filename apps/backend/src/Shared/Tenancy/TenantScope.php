<?php

declare(strict_types=1);

namespace EventOS\Shared\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Restricts every query on a tenant-scoped model to the current organization.
 * Without a tenant context the query is refused (MissingTenantContext).
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where(
            $model->qualifyColumn('organization_id'),
            app(TenantContext::class)->id(),
        );
    }
}
