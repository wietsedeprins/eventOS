<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Http\Resources;

use EventOS\Modules\Payments\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Refund */
final class RefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'request_id' => $this->request_uuid,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'reason' => $this->reason,
            'failure_code' => $this->failure_code,
            'sale' => $this->whenLoaded('sale', fn () => $this->sale?->uuid),
            'items' => $this->items,
            'payment' => $this->whenLoaded('paymentIntent', fn () => $this->paymentIntent?->uuid),
            'completed_at' => $this->completed_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
