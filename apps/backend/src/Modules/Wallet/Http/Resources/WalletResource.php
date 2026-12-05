<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Resources;

use EventOS\Modules\Events\Http\Resources\PublicEventResource;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\WalletSnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Wallet */
final class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $balance = $this->balance;
        $qr = $this->relationLoaded('activeQrMedium') ? $this->getRelation('activeQrMedium') : null;

        return [
            'id' => $this->uuid,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'balance' => [
                'available' => $balance->balance ?? 0,
                'reserved_offline' => $balance->pending_offline ?? 0,
                'version' => $balance->version ?? 0,
                'as_of' => ($balance?->updated_at ?? $this->created_at)->toIso8601ZuluString(),
            ],
            'snapshot' => app(WalletSnapshot::class)->for($this->resource),
            'event' => PublicEventResource::make($this->event),
            'qr' => $this->when($this->relationLoaded('activeQrMedium'), fn () => QrMediumResource::summary($qr)),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
