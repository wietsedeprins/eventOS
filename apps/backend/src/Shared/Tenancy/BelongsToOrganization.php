<?php

declare(strict_types=1);

namespace EventOS\Shared\Tenancy;

use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Marks an Eloquent model as tenant-scoped.
 *
 * - All queries are filtered on the current organization (TenantScope).
 * - organization_id is filled from the tenant context on create, and may not
 *   differ from it.
 * - organization_id can never be changed after creation.
 *
 * Platform code that legitimately needs cross-tenant access must call
 * Model::acrossTenants(), which is easy to grep for in reviews.
 *
 * @property int $organization_id
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (self $model): void {
            $context = app(TenantContext::class);

            if ($model->organization_id === null) {
                $model->organization_id = $context->id();

                return;
            }

            if ($context->has() && $model->organization_id !== $context->id()) {
                throw new LogicException('Cannot create a record for another organization than the current tenant.');
            }
        });

        static::updating(function (self $model): void {
            if ($model->isDirty('organization_id')) {
                throw new LogicException('organization_id is immutable.');
            }
        });
    }

    /** @return Builder<static> */
    public static function acrossTenants(): Builder
    {
        return static::query()->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
