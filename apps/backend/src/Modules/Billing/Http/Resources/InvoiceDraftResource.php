<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Resources;

use EventOS\Modules\Billing\Models\InvoiceDraft;
use EventOS\Modules\Billing\Models\InvoiceDraftLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InvoiceDraft */
final class InvoiceDraftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'period' => $this->period,
            'status' => $this->status,
            'total' => ['amount' => $this->total, 'currency' => $this->currency],
            'generated_at' => $this->generated_at->toIso8601ZuluString(),
            'approved_at' => $this->approved_at?->toIso8601ZuluString(),
            'voided_at' => $this->voided_at?->toIso8601ZuluString(),
            'void_reason' => $this->void_reason,
            'external_reference' => $this->external_reference,
            'organization' => $this->whenLoaded('organization', fn () => [
                'id' => $this->organization->uuid, 'name' => $this->organization->name,
            ]),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn (InvoiceDraftLine $l) => [
                'id' => $l->id,
                'kind' => $l->kind,
                'description' => $l->description,
                'quantity' => (float) $l->quantity,
                'unit_amount' => $l->unit_amount,
                'amount' => $l->amount,
                'reason' => $l->reason,
            ])->values()),
            'basis' => $this->when($request->routeIs('admin.invoices.show'), fn () => $this->basis),
        ];
    }
}
