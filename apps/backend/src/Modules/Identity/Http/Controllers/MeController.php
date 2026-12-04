<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Http\Requests\ChangePasswordRequest;
use EventOS\Modules\Identity\Http\Requests\UpdateProfileRequest;
use EventOS\Modules\Identity\Http\Resources\UserResource;
use EventOS\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class MeController
{
    public function show(Request $request): UserResource
    {
        return UserResource::make($request->user());
    }

    public function update(UpdateProfileRequest $request, AuditLogger $audit): UserResource
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($request, $user, $audit): void {
            $original = $user->getOriginal();
            $user->fill($request->validated())->save();

            if ($user->wasChanged()) {
                $audit->record('user.profile_updated', $user, AuditLogger::diff($original, $user), false);
            }
        });

        return UserResource::make($user);
    }

    /** Changing the password revokes every other token of the user. */
    public function changePassword(ChangePasswordRequest $request, AuditLogger $audit): Response
    {
        /** @var User $user */
        $user = $request->user();
        $current = $user->currentAccessToken();

        DB::transaction(function () use ($request, $user, $current, $audit): void {
            $user->forceFill(['password' => $request->string('password')->value()])->save();
            $user->tokens()
                ->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))
                ->delete();
            $audit->record('auth.password_changed', $user, [], false);
        });

        return response()->noContent();
    }
}
