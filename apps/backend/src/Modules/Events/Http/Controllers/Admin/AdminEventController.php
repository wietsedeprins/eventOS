<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Controllers\Admin;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Http\Resources\EventResource;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Platform Admin: read-only overview of events across all organizations. */
final class AdminEventController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['sometimes', Rule::enum(EventStatus::class)],
            'organization' => ['sometimes', 'uuid'],
            'search' => ['sometimes', 'string', 'max:100'],
        ]);

        $events = Event::acrossTenants()
            ->with('organization')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('organization'), fn ($q) => $q->whereIn(
                'organization_id',
                Organization::query()->select('id')->where('uuid', $request->string('organization')->value()),
            ))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('city', 'like', $term));
            })
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return EventResource::collection($events);
    }
}
