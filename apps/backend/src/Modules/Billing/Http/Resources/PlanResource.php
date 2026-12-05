<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Resources;

use EventOS\Modules\Billing\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Plan */
final class PlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'key' => $this->key,
            'name' => $this->name,
            'description' => $this->description,
            'price_monthly' => ['amount' => $this->price_monthly, 'currency' => $this->currency],
            'trial_days' => $this->trial_days,
            'limits' => (object) ($this->limits ?? []),
            'modules' => array_values($this->modules ?? []),
            'transaction_fee_bps' => $this->transaction_fee_bps,
            'sort_order' => $this->sort_order,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
        ];
    }
}
