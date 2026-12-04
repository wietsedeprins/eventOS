<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers\Auth;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\CredentialRevoker;
use EventOS\Modules\Identity\Authorization\TokenIssuer;
use EventOS\Modules\Identity\Http\Requests\LoginRequest;
use EventOS\Modules\Identity\Http\Requests\RegisterRequest;
use EventOS\Modules\Identity\Http\Resources\UserResource;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

final class AuthController
{
    public function __construct(
        private readonly TokenIssuer $tokens,
        private readonly AuditLogger $audit,
        private readonly CredentialRevoker $revoker,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::query()->create($request->safe()->only(['name', 'email', 'password', 'locale']));
            $this->audit->record('auth.registered', $user, [], false, $user);

            return $user;
        });

        return response()->json([
            'data' => UserResource::make($user->refresh())->resolve($request),
            'auth' => $this->signIn($request, $user),
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', mb_strtolower(trim($request->string('email')->value())))->first();
        $password = $request->string('password')->value();

        // Always run a hash check, so response time does not reveal whether the account exists.
        $valid = Hash::check($password, $user?->password ?? self::dummyHash());

        if ($user === null || ! $valid) {
            if ($user !== null) {
                $this->audit->record('auth.login_failed', $user, [], false, $user);
            }

            throw new DomainRuleViolation('invalid_credentials', 'Ongeldige aanmeldgegevens.', 401);
        }

        if (! $user->isActive()) {
            throw new DomainRuleViolation('account_disabled', 'Dit account is gedeactiveerd.', 403);
        }

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $password])->save();
        }

        $auth = $this->signIn($request, $user);
        $this->audit->record('auth.login', $user, ['method' => $auth['token_type']], false, $user);

        return response()->json([
            'data' => UserResource::make($user)->resolve($request),
            'auth' => $auth,
        ]);
    }

    /**
     * First-party SPAs (requests from a stateful domain, which carry a session) get a
     * server-side session cookie. Every other client receives a short-lived bearer token.
     *
     * @return array<string, string|null>
     */
    private function signIn(Request $request, User $user): array
    {
        if (! $request->hasSession()) {
            return $this->tokens->issue($user, $request->input('device_name'));
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();

        return ['token' => null, 'token_type' => 'session', 'expires_at' => null];
    }

    private function endSession(Request $request): void
    {
        Auth::guard('web')->logout();
        // The sanctum guard caches the user; forget it so the fresh, anonymous session is not tied to them.
        Auth::guard('sanctum')->forgetUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(bin2hex(random_bytes(16)));
    }

    public function logout(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        } elseif ($request->hasSession()) {
            $this->endSession($request);
        }

        $this->audit->record('auth.logout', $user, [], false);

        return response()->noContent();
    }

    public function logoutAll(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $revoked = $this->revoker->revokeAll($user);

        if ($request->hasSession()) {
            $this->endSession($request);
        }

        $this->audit->record('auth.logout_all', $user, ['revoked_tokens' => $revoked['tokens'], 'revoked_sessions' => $revoked['sessions']], false);

        return response()->noContent();
    }
}
