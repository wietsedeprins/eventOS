<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Authorization\EventAccess;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Http\Requests\ChangeEventStatusRequest;
use EventOS\Modules\Events\Http\Requests\StoreEventRequest;
use EventOS\Modules\Events\Http\Requests\UpdateEventRequest;
use EventOS\Modules\Events\Http\Resources\EventResource;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Saas\Entitlements;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class EventController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
        private readonly Entitlements $entitlements,
    ) {}

    public function index(Request $request, Organization $organization, EventAccess $access): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['sometimes', Rule::enum(EventStatus::class)],
            'search' => ['sometimes', 'string', 'max:100'],
            'include_archived' => ['sometimes', 'boolean'],
        ]);

        $events = $access->visibleEvents($this->tenant->membership())
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            // Archived events are hidden by default, unless asked for explicitly.
            ->when(! $request->filled('status') && ! $request->boolean('include_archived'), fn ($q) => $q->where('status', '!=', EventStatus::Archived->value))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('venue', 'like', $term)->orWhere('city', 'like', $term));
            })
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return EventResource::collection($events);
    }

    public function store(StoreEventRequest $request, Organization $organization): JsonResponse
    {
        $event = DB::transaction(function () use ($request, $organization): Event {
            $this->entitlements->lockOrganization($organization->id);
            $this->entitlements->ensureWithinLimit($organization->id, Entitlements::LIMIT_EVENTS);

            $data = $request->validated();
            $event = new Event($data);
            $event->slug = $this->uniqueSlug($data['slug'] ?? null, $data['name']);
            $event->timezone = $data['timezone'] ?? $organization->default_timezone;
            $event->currency = $data['currency'] ?? $organization->default_currency;
            $event->status = EventStatus::Draft;
            $event->status_changed_at = now();
            $event->created_by_user_id = $request->user()->id;
            $event->save();

            $this->audit->record('event.created', $event, ['name' => $event->name]);

            return $event;
        });

        return EventResource::detailed($event->refresh())->response()->setStatusCode(201);
    }

    public function show(Organization $organization, Event $event): EventResource
    {
        Gate::authorize('view', $event);

        return EventResource::detailed($event);
    }

    public function update(UpdateEventRequest $request, Organization $organization, Event $event): EventResource
    {
        DB::transaction(function () use ($request, $event): void {
            $original = $event->getOriginal();
            $event->fill($request->validated());
            if ($request->has('slug') && $request->input('slug') === null) {
                $event->slug = $original['slug'];
            }
            $event->save();

            if ($event->wasChanged()) {
                $this->audit->record('event.updated', $event, AuditLogger::diff($original, $event));
            }
        });

        return EventResource::detailed($event);
    }

    public function changeStatus(ChangeEventStatusRequest $request, Organization $organization, Event $event): EventResource
    {
        $target = EventStatus::from($request->string('status')->value());

        $event = DB::transaction(function () use ($event, $target): Event {
            /** @var Event $locked */
            $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
            $from = $locked->status;

            if (! $from->canTransitionTo($target)) {
                throw new DomainRuleViolation('invalid_status_transition', "Statuswijziging van '{$from->value}' naar '{$target->value}' is niet toegestaan.");
            }

            $locked->status = $target;
            $locked->status_changed_at = now();
            $locked->save();

            $this->audit->record('event.status_changed', $locked, ['from' => $from->value, 'to' => $target->value]);

            return $locked;
        });

        return EventResource::detailed($event);
    }

    public function destroy(Organization $organization, Event $event): Response
    {
        Gate::authorize('delete', $event);

        if ($event->status !== EventStatus::Draft) {
            throw new DomainRuleViolation('event_not_draft', 'Enkel conceptevenementen kunnen verwijderd worden.');
        }

        DB::transaction(function () use ($event): void {
            $event->delete();
            $this->audit->record('event.deleted', $event, ['name' => $event->name]);
        });

        return response()->noContent();
    }

    private function uniqueSlug(?string $requested, string $name): string
    {
        $base = Str::limit(Str::slug($requested ?: $name), 55, '') ?: 'evenement';
        $slug = $base;

        while (Event::query()->withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(4));
        }

        return $slug;
    }
}
