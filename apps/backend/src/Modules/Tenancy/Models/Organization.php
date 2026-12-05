<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Models;

use EventOS\Modules\Tenancy\Database\Factories\OrganizationFactory;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * The tenant. All tenant-scoped data carries organization_id.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $slug
 * @property string|null $legal_name
 * @property string|null $vat_number
 * @property string $country
 * @property string $default_currency
 * @property string $default_timezone
 * @property string $default_locale
 * @property OrganizationStatus $status
 * @property string|null $status_reason
 * @property Carbon|null $status_changed_at
 * @property int|null $created_by_user_id
 * @property Carbon $created_at
 */
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, HasPublicUuid;

    protected $fillable = [
        'name', 'slug', 'legal_name', 'vat_number', 'country',
        'default_currency', 'default_timezone', 'default_locale',
    ];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'status' => OrganizationStatus::class,
            'status_changed_at' => 'datetime',
        ];
    }

    protected static function newFactory(): OrganizationFactory
    {
        return OrganizationFactory::new();
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return HasOne<Branding, $this> */
    public function branding(): HasOne
    {
        return $this->hasOne(Branding::class)->withoutGlobalScope(TenantScope::class);
    }
}
