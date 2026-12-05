<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Authorization\EventAccess;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Http\Resources\TerminalAssignmentResource;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\Models\TerminalAssignment;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Staff POS access: assign a user to a point of sale (all its terminals) or to one terminal.
 * Only users who may sell at the event (event.sales.create through their role) can be assigned.
 */
final class TerminalAssignmentController
{
    private const RELATIONS = ['user', 'pointOfSale', 'terminal'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventAccess $access,
    ) {}

    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('managePos', $event);
        $data = $request->validate([
            'user' => ['nullable', 'uuid'],
            'point_of_sale' => ['nullable', 'uuid'],
            'include_revoked' => ['nullable', 'boolean'],
        ]);

        return TerminalAssignmentResource::collection(
            TerminalAssignment::query()->with(self::RELATIONS)
                ->where('event_id', $event->id)
                ->when(! $request->boolean('include_revoked'), fn ($q) => $q->whereNull('revoked_at'))
                ->when($data['user'] ?? null, fn ($q, $u) => $q->whereHas('user', fn ($u2) => $u2->where('uuid', $u)))
                ->when($data['point_of_sale'] ?? null, fn ($q, $p) => $q->whereHas('pointOfSale', fn ($p2) => $p2->where('uuid', $p)))
                ->orderByDesc('id')->get()
        );
    }

    public function store(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $data = $request->validate([
            'user' => ['required', 'uuid'],
            'point_of_sale' => ['required_without:terminal', 'nullable', 'uuid'],
            'terminal' => ['nullable', 'uuid'],
        ]);

        $terminal = isset($data['terminal']) ? Terminal::query()->where('event_id', $event->id)->where('uuid', $data['terminal'])->firstOrFail() : null;
        $pos = $terminal !== null ? $terminal->pointOfSale : PointOfSaleController::find($event, (string) $data['point_of_sale']);
        if ($terminal !== null && isset($data['point_of_sale']) && $pos->uuid !== $data['point_of_sale']) {
            throw new DomainRuleViolation('terminal_not_in_point_of_sale', 'Deze terminal hoort niet bij dat verkooppunt.', 422);
        }

        // Only members of this organization; 404 for anyone else (no user enumeration across tenants).
        /** @var User $staff */
        $staff = User::query()->where('uuid', $data['user'])
            ->whereHas('memberships', fn ($q) => $q->where('organization_id', $event->organization_id))
            ->firstOrFail();
        if (! $this->access->memberHolds($staff, $event, Permissions::EVENT_SALES_CREATE)) {
            throw new DomainRuleViolation('user_cannot_sell', 'Deze gebruiker heeft geen kassarechten voor dit evenement. Geef eerst een evenementrol met verkooprechten.', 422);
        }

        $existing = TerminalAssignment::query()->where('user_id', $staff->id)->where('point_of_sale_id', $pos->id)
            ->where('terminal_id', $terminal?->id)->whereNull('revoked_at')->first();
        if ($existing !== null) {
            return response()->json(['data' => TerminalAssignmentResource::make($existing->load(self::RELATIONS))]);
        }

        /** @var User $actor */
        $actor = $request->user();
        $assignment = TerminalAssignment::query()->create([
            'event_id' => $event->id,
            'point_of_sale_id' => $pos->id,
            'terminal_id' => $terminal?->id,
            'user_id' => $staff->id,
            'assigned_by_user_id' => $actor->id,
        ]);
        $this->audit->record('terminal_assignment.created', $assignment, ['user' => $staff->uuid, 'point_of_sale' => $pos->uuid, 'terminal' => $terminal?->uuid], null, $actor);

        return response()->json(['data' => TerminalAssignmentResource::make($assignment->load(self::RELATIONS))], 201);
    }

    public function destroy(Request $request, Organization $organization, Event $event, string $assignment): TerminalAssignmentResource
    {
        Gate::authorize('managePos', $event);
        $model = TerminalAssignment::query()->where('event_id', $event->id)->where('uuid', $assignment)->firstOrFail();
        /** @var User $actor */
        $actor = $request->user();

        if ($model->revoked_at === null) {
            $model->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $actor->id])->save();
            $this->audit->record('terminal_assignment.revoked', $model, ['user' => $model->user->uuid], null, $actor);
        }

        return TerminalAssignmentResource::make($model->load(self::RELATIONS));
    }
}
