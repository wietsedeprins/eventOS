<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Resources;

use EventOS\Modules\Events\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/** @mixin Event */
final class EventResource extends JsonResource
{
    private bool $withAbilities = false;

    /** Single-event responses include what the current user may do with it (for the UI only; the API checks again). */
    public static function detailed(Event $event): self
    {
        $resource = new self($event);
        $resource->withAbilities = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'visitor_info' => $this->visitor_info,
            'venue' => $this->venue,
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
            'is_editable' => $this->status->isEditable(),
            'allowed_transitions' => array_map(fn ($s) => $s->value, $this->status->allowedTransitions()),
            'status_changed_at' => $this->status_changed_at?->toIso8601ZuluString(),
            // Only eager-loaded on the Platform Admin boundary (cross-tenant listings).
            'organization' => $this->whenLoaded('organization', fn () => ['id' => $this->organization->uuid, 'name' => $this->organization->name]),
            'abilities' => $this->when($this->withAbilities && $request->user() !== null, fn () => [
                'update' => Gate::allows('update', $this->resource),
                'change_status' => Gate::allows('changeStatus', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
                'view_members' => Gate::allows('viewMembers', $this->resource),
                'manage_members' => Gate::allows('manageMembers', $this->resource),
                'manage_content' => Gate::allows('manageContent', $this->resource),
            ]),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
