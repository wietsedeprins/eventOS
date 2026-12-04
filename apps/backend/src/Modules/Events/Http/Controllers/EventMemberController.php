<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Http\Requests\StoreEventMemberRequest;
use EventOS\Modules\Events\Http\Requests\UpdateEventMemberRequest;
use EventOS\Modules\Events\Http\Resources\EventMemberResource;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Events\Models\EventUser;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class EventMemberController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('viewMembers', $event);

        $members = EventUser::query()
            ->with(['user', 'role'])
            ->where('event_id', $event->id)
            ->orderBy('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return EventMemberResource::collection($members);
    }

    public function store(StoreEventMemberRequest $request, Organization $organization, Event $event): JsonResponse
    {
        // Only members of THIS organization can be assigned (tenant-scoped lookup).
        $membership = Membership::query()
            ->with('user')
            ->whereHas('user', fn ($q) => $q->where('uuid', $request->string('user')->value()))
            ->where('status', MembershipStatus::Active)
            ->first();

        if ($membership === null) {
            throw ValidationException::withMessages(['user' => 'Deze gebruiker is geen actief lid van de organisatie.']);
        }

        $role = Role::findByKey($request->string('role')->value());

        $assignment = DB::transaction(function () use ($event, $membership, $role, $request): EventUser {
            if (EventUser::query()->where('event_id', $event->id)->where('user_id', $membership->user_id)->exists()) {
                throw new DomainRuleViolation('already_assigned', 'Deze gebruiker is al aan het evenement toegewezen.');
            }

            $assignment = EventUser::query()->create([
                'event_id' => $event->id,
                'user_id' => $membership->user_id,
                'role_id' => $role->id,
                'assigned_by_user_id' => $request->user()->id,
            ]);

            $this->audit->record('event_member.added', $assignment, [
                'event' => $event->uuid,
                'user' => $membership->user->uuid,
                'role' => $role->key,
            ]);

            return $assignment;
        });

        return EventMemberResource::make($assignment->load(['user', 'role']))->response()->setStatusCode(201);
    }

    public function update(UpdateEventMemberRequest $request, Organization $organization, Event $event, EventUser $eventMember): EventMemberResource
    {
        $this->ensureBelongsToEvent($event, $eventMember);
        $role = Role::findByKey($request->string('role')->value());

        DB::transaction(function () use ($eventMember, $role, $event): void {
            $from = $eventMember->role->key;
            $eventMember->role()->associate($role)->save();

            $this->audit->record('event_member.updated', $eventMember, [
                'event' => $event->uuid,
                'role' => ['from' => $from, 'to' => $role->key],
            ]);
        });

        return EventMemberResource::make($eventMember->load(['user', 'role']));
    }

    public function destroy(Organization $organization, Event $event, EventUser $eventMember): Response
    {
        Gate::authorize('manageMembers', $event);
        $this->ensureBelongsToEvent($event, $eventMember);

        DB::transaction(function () use ($eventMember, $event): void {
            $eventMember->delete();
            $this->audit->record('event_member.removed', $eventMember, [
                'event' => $event->uuid,
                'user' => $eventMember->user->uuid,
            ]);
        });

        return response()->noContent();
    }

    private function ensureBelongsToEvent(Event $event, EventUser $eventMember): void
    {
        if ($eventMember->event_id !== $event->id) {
            abort(404);
        }
    }
}
