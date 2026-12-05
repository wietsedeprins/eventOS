<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Resources;

use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Wallet */
final class OrganizerWalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $balance = $this->balances();

        return [
            'id' => $this->uuid,
            'status' => $this->status->value,
            'blocked_reason' => $this->blocked_reason,
            'currency' => $this->currency,
            'visitor' => $this->whenLoaded('visitor', fn () => ['id' => $this->visitor->uuid, 'name' => $this->visitor->name, 'email' => $this->visitor->email]),
            'balance' => [
                'available' => $balance['available'],
                'reserved_offline' => $balance['reserved_offline'],
                'version' => $balance['version'],
                'as_of' => $balance['as_of']->toIso8601ZuluString(),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
