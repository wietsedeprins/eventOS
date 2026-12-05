<?php

declare(strict_types=1);

namespace EventOS\Modules\Catalog\Models;

use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A product of one event. Prices live in product_prices (history, optional override per
 * point of sale); the product only carries what does not change per sale moment.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int|null $product_category_id
 * @property string $name
 * @property string|null $description
 * @property string|null $sku
 * @property string $vat_rate
 * @property int $deposit_amount
 * @property bool $is_active
 * @property int $sort_order
 * @property-read ProductCategory|null $category
 */
class Product extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const VAT_RATES = ['0', '6', '12', '21'];

    protected $guarded = ['id', 'organization_id', 'uuid'];

    protected $attributes = ['deposit_amount' => 0, 'is_active' => true, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['deposit_amount' => 'integer', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return BelongsTo<ProductCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    /** @return HasMany<ProductPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    /** @return HasMany<ProductPrice, $this> Prices in force now (default and per point of sale). */
    public function currentPrices(): HasMany
    {
        return $this->hasMany(ProductPrice::class)->whereNull('valid_until');
    }

    /** @return BelongsToMany<PointOfSale, $this> */
    public function pointsOfSale(): BelongsToMany
    {
        return $this->belongsToMany(PointOfSale::class, 'point_of_sale_products')->withPivot('sort_order')->withTimestamps();
    }
}
