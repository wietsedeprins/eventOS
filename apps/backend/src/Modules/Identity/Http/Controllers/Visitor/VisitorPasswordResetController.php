<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers\Visitor;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\VisitorTokenIssuer;
use EventOS\Modules\Identity\Http\Requests\ForgotPasswordRequest;
use EventOS\Modules\Identity\Http\Requests\ResetPasswordRequest;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

final class VisitorPasswordResetController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly VisitorTokenIssuer $tokens,
    ) {}

    /** Always answers 202 with the same body: account existence is never revealed. */
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $email = mb_strtolower(trim($request->string('email')->value()));
        $visitor = Visitor::query()->where('email', $email)->first();

        if ($visitor !== null && $visitor->isActive()) {
            $status = Password::broker('visitors')->sendResetLink(['email' => $email]);

            if ($status === Password::RESET_LINK_SENT) {
                $this->audit->record('visitor.password_reset_requested', $visitor, [], false, $visitor);
            }
        }

        return response()->json([
            'message' => 'Als er een account bestaat voor dit e-mailadres, is er een herstelcode verstuurd.',
        ], 202);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::broker('visitors')->reset(
            [
                'email' => mb_strtolower(trim($request->string('email')->value())),
                'password' => $request->string('password')->value(),
                'token' => $request->string('token')->value(),
            ],
            function (Visitor $visitor, string $password): void {
                $visitor->forceFill(['password' => $password])->save();
                // A reset signs every installation out.
                $this->tokens->revokeAll($visitor);
                $this->audit->record('visitor.password_reset', $visitor, [], false, $visitor);
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw new DomainRuleViolation('invalid_reset_token', 'Deze herstelcode is ongeldig of verlopen.', 422);
        }

        return response()->json(['message' => 'Je wachtwoord is gewijzigd. Je kan je nu aanmelden.']);
    }
}
