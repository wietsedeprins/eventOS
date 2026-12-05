<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Models;

use EventOS\Modules\Events\Database\Factories\EventFactory;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $visitor_info
 * @property string|null $venue
 * @property string|null $address_line
 * @property string|null $postal_code
 * @property string|null $city
 * @property string|null $country
 * @property float|null $latitude
 * @property float|null $longitude
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string $timezone
 * @property string $currency
 * @property EventStatus $status
 * @property Carbon|null $status_changed_at
 * @property int|null $created_by_user_id
 * @property Carbon $created_at
 */
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use BelongsToOrganization, HasFactory, HasPublicUuid, SoftDeletes;

    protected $fillable = [
        'name', 'slug', 'description', 'visitor_info', 'venue', 'address_line', 'postal_code', 'city', 'country',
        'latitude', 'longitude', 'starts_at', 'ends_at', 'timezone', 'currency',
    ];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'status' => EventStatus::class,
            'latitude' => 'float',
            'longitude' => 'float',
            'status_changed_at' => 'datetime',
        ];
    }

    protected static function newFactory(): EventFactory
    {
        return EventFactory::new();
    }

    /** @return HasMany<EventUser, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(EventUser::class);
    }
}
