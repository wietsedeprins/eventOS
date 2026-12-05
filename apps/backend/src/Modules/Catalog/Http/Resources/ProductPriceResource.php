<?php

declare(strict_types=1);

namespace EventOS\Modules\Catalog\Http\Resources;

use EventOS\Modules\Catalog\Models\ProductPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProductPrice */
final class ProductPriceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'amount' => $this->amount,
            'point_of_sale' => $this->whenLoaded('pointOfSale', fn () => $this->pointOfSale?->uuid),
            'valid_from' => $this->valid_from->format('Y-m-d\TH:i:s.u\Z'),
            'valid_until' => $this->valid_until?->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
