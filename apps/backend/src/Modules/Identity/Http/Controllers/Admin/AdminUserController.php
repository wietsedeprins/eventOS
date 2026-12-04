<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers\Admin;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Http\Resources\UserResource;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AdminUserController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['search' => ['sometimes', 'string', 'max:100']]);

        $users = User::query()
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->where(fn ($q) => $q->where('email', 'like', $term)->orWhere('name', 'like', $term));
            })
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return UserResource::collection($users);
    }

    public function show(User $user): UserResource
    {
        return UserResource::make($user);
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
                $user->tokens()->delete();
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
