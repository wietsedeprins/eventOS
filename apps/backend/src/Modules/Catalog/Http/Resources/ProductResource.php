<?php

declare(strict_types=1);

namespace EventOS\Modules\Catalog\Http\Resources;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Management view of a product: default price, per-point-of-sale overrides, linked points of sale.
 *
 * @mixin Product
 */
final class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $prices = $this->relationLoaded('currentPrices') ? $this->currentPrices : null;

        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'description' => $this->description,
            'sku' => $this->sku,
            'category' => $this->whenLoaded('category', fn () => $this->category?->uuid),
            'vat_rate' => $this->vat_rate,
            'deposit_amount' => $this->deposit_amount,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
            'price' => $prices?->firstWhere('point_of_sale_id', null)?->amount,
            'price_overrides' => $prices === null ? null : $prices->whereNotNull('point_of_sale_id')->map(fn (ProductPrice $p) => [
                'point_of_sale' => $p->pointOfSale?->uuid,
                'amount' => $p->amount,
            ])->values(),
            'points_of_sale' => $this->whenLoaded('pointsOfSale', fn () => $this->pointsOfSale->pluck('uuid')->values()),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
