<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Authorization;

use EventOS\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs a user in after a successful login or registration.
 *
 * First-party SPAs (requests from a stateful domain, which carry a session) get a
 * server-side session cookie. Every other client receives a short-lived bearer token.
 */
final class SignIn
{
    public function __construct(private readonly TokenIssuer $tokens) {}

    /** @return array{token: string|null, token_type: string, expires_at: string|null} */
    public function handle(Request $request, User $user): array
    {
        if (! $request->hasSession()) {
            return $this->tokens->issue($user, $request->input('device_name'));
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();

        return ['token' => null, 'token_type' => 'session', 'expires_at' => null];
    }

    public function end(Request $request): void
    {
        Auth::guard('web')->logout();
        // The sanctum guard caches the user; forget it so the fresh, anonymous session is not tied to them.
        Auth::guard('sanctum')->forgetUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
