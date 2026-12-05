<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Controllers;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Http\Resources\PublicEventResource;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Public event catalogue for the visitor app: only published or live events of active
 * organizations. Deliberately cross-tenant (read-only, public fields only).
 */
final class PublicEventController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            // Branded apps are locked to one organization (docs/BRANDED-APPS.md).
            'organization' => ['nullable', 'uuid'],
        ]);

        $events = self::visible()
            ->when($data['q'] ?? null, function (Builder $query, string $q): void {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(fn (Builder $w) => $w->where('name', 'like', $like)->orWhere('city', 'like', $like)->orWhere('venue', 'like', $like));
            })
            ->when($data['organization'] ?? null, fn (Builder $query, string $org) => $query->whereHas('organization', fn (Builder $q) => $q->where('uuid', $org)))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->paginate($data['per_page'] ?? 20);

        return PublicEventResource::collection($events);
    }

    public function show(string $event): PublicEventResource
    {
        return PublicEventResource::make(self::findVisible($event));
    }

    /** @return Builder<Event> */
    public static function visible(): Builder
    {
        return Event::acrossTenants()
            ->whereIn('status', [EventStatus::Published, EventStatus::Live])
            ->where('ends_at', '>=', now()->subDay())
            ->whereHas('organization', fn (Builder $q) => $q->where('status', OrganizationStatus::Active))
            ->with('organization.branding');
    }

    /** Unknown, draft, closed or of an inactive organization: always 404 (existence is not leaked). */
    public static function findVisible(string $uuid): Event
    {
        return self::visible()->where('uuid', $uuid)->firstOrFail();
    }
}
