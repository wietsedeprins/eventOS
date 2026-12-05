<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Resources;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Support\Presenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a visitor (or anyone) may see of an event: no internal fields, no members, no status history.
 *
 * @mixin Event
 */
final class PublicEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $organization = $this->organization;

        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'description' => $this->description,
            'visitor_info' => $this->visitor_info,
            'location' => [
                'venue' => $this->venue,
                'address_line' => $this->address_line,
                'postal_code' => $this->postal_code,
                'city' => $this->city,
                'country' => $this->country,
                'latitude' => $this->latitude,
                'longitude' => $this->longitude,
            ],
            'starts_at' => $this->starts_at->toIso8601ZuluString(),
            'ends_at' => $this->ends_at->toIso8601ZuluString(),
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'organizer' => [
                'id' => $organization->uuid,
                'name' => $organization->branding?->display_name ?? $organization->name,
            ],
            // The event's own branding (visitor app settings) overrides the organization's.
            'branding' => Presenter::branding(EventExperience::acrossTenants()->where('event_id', $this->id)->first(), $organization->branding),
        ];
    }
}
