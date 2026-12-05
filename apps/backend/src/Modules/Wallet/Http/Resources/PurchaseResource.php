<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Resources;

use EventOS\Modules\Wallet\Models\Purchase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Purchase */
final class PurchaseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'wallet' => $this->whenLoaded('wallet', fn () => $this->wallet->uuid),
            'amount' => $this->amount,
            'vat_amount' => $this->vat_amount,
            'deposit_amount' => $this->deposit_amount,
            'refunded_amount' => $this->refunded_amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'lines' => $this->lines,
            'point_of_sale' => $this->point_of_sale,
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
