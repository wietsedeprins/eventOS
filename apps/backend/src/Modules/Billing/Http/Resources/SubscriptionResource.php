<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Resources;

use EventOS\Modules\Billing\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Subscription */
final class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'plan' => PlanResource::make($this->plan)->resolve($request),
            'status' => $this->status->value,
            'trial_ends_at' => $this->trial_ends_at?->toIso8601ZuluString(),
            'started_at' => $this->started_at->toIso8601ZuluString(),
            'ended_at' => $this->ended_at?->toIso8601ZuluString(),
            // Only eager-loaded on the Platform Admin boundary.
            'organization' => $this->whenLoaded('organization', fn () => [
                'id' => $this->organization->uuid, 'name' => $this->organization->name, 'status' => $this->organization->status->value,
            ]),
        ];
    }
}
