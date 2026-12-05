<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers\Auth;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\CredentialRevoker;
use EventOS\Modules\Identity\Http\Requests\ForgotPasswordRequest;
use EventOS\Modules\Identity\Http\Requests\ResetPasswordRequest;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

final class PasswordResetController
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Always answers 202 with the same body: account existence is never revealed. */
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $email = mb_strtolower(trim($request->string('email')->value()));
        $user = User::query()->where('email', $email)->first();

        if ($user !== null && $user->isActive()) {
            $status = Password::broker()->sendResetLink(['email' => $email]);

            if ($status === Password::RESET_LINK_SENT) {
                $this->audit->record('auth.password_reset_requested', $user, [], false, $user);
            }
        }

        return response()->json([
            'message' => 'Als er een account bestaat voor dit e-mailadres, is er een herstellink verstuurd.',
        ], 202);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::broker()->reset(
            [
                'email' => mb_strtolower(trim($request->string('email')->value())),
                'password' => $request->string('password')->value(),
                'token' => $request->string('token')->value(),
            ],
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();
                // A reset invalidates every existing session/token.
                app(CredentialRevoker::class)->revokeAll($user);
                $this->audit->record('auth.password_reset', $user, [], false, $user);
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw new DomainRuleViolation('invalid_reset_token', 'Deze herstellink is ongeldig of verlopen.', 422);
        }

        return response()->json(['message' => 'Je wachtwoord is gewijzigd. Je kan je nu aanmelden.']);
    }
}
