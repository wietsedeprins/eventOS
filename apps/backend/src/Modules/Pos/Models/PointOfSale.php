<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Models;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Pos\Enums\PointOfSaleType;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A bar, food stand, cash register… of one event. Has one or more terminals.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property string $name
 * @property PointOfSaleType $type
 * @property string|null $location
 * @property bool $is_active
 * @property-read Event $event
 */
class PointOfSale extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'points_of_sale';

    protected $guarded = ['id', 'organization_id', 'uuid'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['type' => PointOfSaleType::class, 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return HasMany<Terminal, $this> */
    public function terminals(): HasMany
    {
        return $this->hasMany(Terminal::class);
    }

    /** @return BelongsToMany<Product, $this> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'point_of_sale_products')->withPivot('sort_order')->withTimestamps();
    }

    /** @return HasMany<TerminalAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(TerminalAssignment::class)->whereNull('revoked_at');
    }
}
