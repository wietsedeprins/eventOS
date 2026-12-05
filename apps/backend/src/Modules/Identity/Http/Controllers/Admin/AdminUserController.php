<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers\Admin;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\CredentialRevoker;
use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Http\Resources\UserResource;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Privacy\AccessLog;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AdminUserController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::enum(UserStatus::class)],
            'platform_admin' => ['sometimes', 'boolean'],
        ]);

        $users = User::query()
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->where(fn ($q) => $q->where('email', 'like', $term)->orWhere('name', 'like', $term));
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->has('platform_admin'), fn ($q) => $q->where('is_platform_admin', $request->boolean('platform_admin')))
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return UserResource::collection($users);
    }

    /** User detail with all organization memberships (cross-tenant, Platform Admin only). */
    public function show(Request $request, User $user, AccessLog $access): JsonResponse
    {
        $access->record('user', $user->uuid, 'view', 1, null);

        $memberships = Membership::acrossTenants()
            ->with(['organization', 'role'])
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get()
            ->map(fn (Membership $m) => [
                'id' => $m->uuid,
                'organization' => ['id' => $m->organization->uuid, 'name' => $m->organization->name, 'status' => $m->organization->status->value],
                'role' => $m->role->key,
                'status' => $m->status->value,
                'joined_at' => $m->joined_at?->toIso8601ZuluString(),
            ]);

        return response()->json([
            'data' => UserResource::make($user)->resolve($request) + [
                'memberships' => $memberships,
                'active_tokens' => $user->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            ],
        ]);
    }

    public function changeStatus(Request $request, User $user, AuditLogger $audit): UserResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(UserStatus::class)],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        if ($user->is($request->user())) {
            throw new DomainRuleViolation('cannot_change_own_status', 'Je kan je eigen account niet deactiveren.');
        }

        DB::transaction(function () use ($user, $data, $audit): void {
            $from = $user->status;
            $user->forceFill(['status' => $data['status']])->save();

            if ($user->status === UserStatus::Disabled) {
                app(CredentialRevoker::class)->revokeAll($user);
            }

            $audit->record('user.status_changed', $user, [
                'from' => $from->value,
                'to' => $user->status->value,
                'reason' => $data['reason'],
            ], false);
        });

        return UserResource::make($user);
    }
}
