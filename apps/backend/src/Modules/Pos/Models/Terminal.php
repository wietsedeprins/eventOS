<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A device at a point of sale. Numbers its own receipts (last_sale_number, under row lock).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $point_of_sale_id
 * @property string $name
 * @property string $status
 * @property int $last_sale_number
 * @property Carbon|null $last_used_at
 * @property-read PointOfSale $pointOfSale
 */
class Terminal extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const ACTIVE = 'active';

    public const DISABLED = 'disabled';

    protected $guarded = ['id', 'organization_id', 'uuid', 'last_sale_number'];

    protected $attributes = ['status' => self::ACTIVE, 'last_sale_number' => 0];

    protected function casts(): array
    {
        return ['last_sale_number' => 'integer', 'last_used_at' => 'datetime'];
    }

    /** @return BelongsTo<PointOfSale, $this> */
    public function pointOfSale(): BelongsTo
    {
        return $this->belongsTo(PointOfSale::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
