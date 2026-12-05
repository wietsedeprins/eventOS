<?php

declare(strict_types=1);

namespace EventOS\Modules\Catalog\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Models\PointOfSale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sets the price of a product (default, or an override for one point of sale).
 *
 * Prices are history: the current price is closed (valid_until = now) and a new row starts
 * at the same instant, so every sale line keeps pointing at the price it was sold for.
 * Under a row lock on the product; a sale takes a shared lock on the same product row, so a
 * price change and a sale of that product are serialized (the sale sees either the old or the
 * new price, never none or two). Passing null as amount removes a point-of-sale override.
 */
final class SetProductPrice
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(Product $product, ?int $amount, ?PointOfSale $pointOfSale, User $user): ?ProductPrice
    {
        $price = DB::transaction(function () use ($product, $amount, $pointOfSale, $user): ?ProductPrice {
            Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $now = Carbon::now();

            $current = ProductPrice::query()
                ->where('product_id', $product->id)
                ->where('point_of_sale_id', $pointOfSale?->id)
                ->whereNull('valid_until')
                ->lockForUpdate()
                ->first();

            if ($current !== null && $current->amount === $amount) {
                return $current;
            }
            $current?->forceFill(['valid_until' => $now])->save();

            if ($amount === null) {
                return null;
            }

            return ProductPrice::query()->create([
                'product_id' => $product->id,
                'point_of_sale_id' => $pointOfSale?->id,
                'amount' => $amount,
                'valid_from' => $now,
                'created_by_user_id' => $user->id,
            ]);
        }, 3);

        $this->audit->record('product.price_set', $product, [
            'amount' => $amount,
            'point_of_sale' => $pointOfSale?->uuid,
        ], null, $user);

        return $price;
    }
}
