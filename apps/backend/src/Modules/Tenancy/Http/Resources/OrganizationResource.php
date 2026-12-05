<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Resources;

use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Organization */
final class OrganizationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'legal_name' => $this->legal_name,
            'vat_number' => $this->vat_number,
            'country' => $this->country,
            'default_currency' => $this->default_currency,
            'default_timezone' => $this->default_timezone,
            'default_locale' => $this->default_locale,
            'status' => $this->status->value,
            'status_reason' => $this->when($request->user()?->is_platform_admin, $this->status_reason),
            'status_changed_at' => $this->status_changed_at?->toIso8601ZuluString(),
            'members_count' => $this->whenCounted('memberships'),
            'branding' => $this->when($this->resource->relationLoaded('branding'), fn () => Branding::present($this->branding)),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
