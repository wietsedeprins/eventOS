<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\CredentialRevoker;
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

    /** Changing the password revokes every other token and session of the user. */
    public function changePassword(ChangePasswordRequest $request, AuditLogger $audit, CredentialRevoker $revoker): Response
    {
        /** @var User $user */
        $user = $request->user();
        $current = $user->currentAccessToken();

        DB::transaction(function () use ($request, $user, $current, $audit, $revoker): void {
            $user->forceFill(['password' => $request->string('password')->value()])->save();
            // Keep only the credential used for this request (token or SPA session).
            $sessionId = $request->hasSession() ? $request->session()->getId() : null;
            $tokenId = $current instanceof PersonalAccessToken ? $current->getKey() : null;
            $revoker->revokeAll($user, $sessionId, $tokenId);
            $audit->record('auth.password_changed', $user, [], false);
        });

        return response()->noContent();
    }
}
