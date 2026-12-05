<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Resources;

use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\SaleItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sale as receipt / payment confirmation. Never contains visitor personal data: the wallet
 * is identified by its uuid only.
 *
 * @mixin Sale
 */
final class SaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'number' => $this->number,
            'receipt_number' => $this->whenLoaded('terminal', fn () => sprintf('%s-%06d', strtoupper(substr($this->terminal->uuid, -6)), $this->number)),
            'status' => $this->status->value,
            'payment' => [
                'method' => 'wallet',
                'status' => 'confirmed',
                'transaction' => $this->whenLoaded('journalEntry', fn () => $this->journalEntry->uuid),
            ],
            'event' => $this->whenLoaded('event', fn () => $this->event->uuid),
            'point_of_sale' => $this->whenLoaded('pointOfSale', fn () => ['id' => $this->pointOfSale->uuid, 'name' => $this->pointOfSale->name, 'type' => $this->pointOfSale->type->value]),
            'terminal' => $this->whenLoaded('terminal', fn () => ['id' => $this->terminal->uuid, 'name' => $this->terminal->name]),
            'wallet' => $this->whenLoaded('wallet', fn () => $this->wallet->uuid),
            'cashier' => $this->whenLoaded('user', fn () => $this->user !== null ? ['id' => $this->user->uuid, 'name' => $this->user->name] : null),
            'amount' => $this->amount,
            'vat_amount' => $this->vat_amount,
            'deposit_amount' => $this->deposit_amount,
            'net_amount' => $this->amount - $this->vat_amount - $this->deposit_amount,
            'refunded_amount' => $this->refunded_amount,
            'currency' => $this->currency,
            'items' => $this->whenLoaded('items', fn () => $this->items->values()->map(fn (SaleItem $item, int $i) => [
                'line' => $i + 1,
                'product' => $item->relationLoaded('product') ? $item->product?->uuid : null,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'vat_rate' => $item->vat_rate,
                'deposit' => $item->deposit,
                'line_total' => $item->line_total,
                'vat_amount' => $item->vat_amount,
                'refunded_quantity' => $item->refunded_quantity,
            ])),
            'refunds' => $this->whenLoaded('refunds', fn () => $this->refunds->map(fn (Refund $r) => [
                'id' => $r->uuid, 'amount' => $r->amount, 'items' => $r->items, 'reason' => $r->reason, 'created_at' => $r->created_at->toIso8601ZuluString(),
            ])),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
