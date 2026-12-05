<?php

declare(strict_types=1);

namespace EventOS\Modules\Catalog\Models;

use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One price period of a product (VAT included, in cents). Rows are never edited except to
 * close them (valid_until) when a new price takes over.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $product_id
 * @property int|null $point_of_sale_id
 * @property int $amount
 * @property Carbon $valid_from
 * @property Carbon|null $valid_until
 * @property int|null $created_by_user_id
 * @property Carbon $created_at
 * @property-read Product $product
 * @property-read PointOfSale|null $pointOfSale
 */
class ProductPrice extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id', 'uuid'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
        ];
    }

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @return BelongsTo<PointOfSale, $this> */
    public function pointOfSale(): BelongsTo
    {
        return $this->belongsTo(PointOfSale::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
