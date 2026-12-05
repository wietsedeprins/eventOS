<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Resources;

use EventOS\Modules\Pos\Models\PointOfSale;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PointOfSale */
final class PointOfSaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'location' => $this->location,
            'is_active' => $this->is_active,
            'terminals' => TerminalResource::collection($this->whenLoaded('terminals')),
            'products_count' => $this->whenCounted('products'),
        ];
    }
}
