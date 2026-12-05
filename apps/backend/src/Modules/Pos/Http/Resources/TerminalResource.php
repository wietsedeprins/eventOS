<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Resources;

use EventOS\Modules\Pos\Models\Terminal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Terminal */
final class TerminalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'status' => $this->status,
            'point_of_sale' => $this->whenLoaded('pointOfSale', fn () => [
                'id' => $this->pointOfSale->uuid,
                'name' => $this->pointOfSale->name,
                'type' => $this->pointOfSale->type->value,
                'is_active' => $this->pointOfSale->is_active,
            ]),
            'last_sale_number' => $this->last_sale_number,
            'last_used_at' => $this->last_used_at?->toIso8601ZuluString(),
        ];
    }
}
