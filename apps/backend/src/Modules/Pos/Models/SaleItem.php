<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Models;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A receipt line. Name, price, VAT rate and deposit are a snapshot taken at the moment of
 * sale: later product or price changes never alter a sale.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $sale_id
 * @property int|null $product_id
 * @property int|null $product_price_id
 * @property string $description
 * @property int $quantity
 * @property int $unit_price
 * @property string $vat_rate
 * @property int $deposit
 * @property int $line_total
 * @property int $vat_amount
 * @property int $refunded_quantity
 * @property-read Product|null $product
 */
class SaleItem extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['refunded_quantity' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'deposit' => 'integer',
            'line_total' => 'integer',
            'vat_amount' => 'integer',
            'refunded_quantity' => 'integer',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
