<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers\Visitor;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\VisitorTokenIssuer;
use EventOS\Modules\Identity\Http\Requests\Visitor\VisitorLoginRequest;
use EventOS\Modules\Identity\Http\Requests\Visitor\VisitorRegisterRequest;
use EventOS\Modules\Identity\Http\Resources\VisitorResource;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Visitor App authentication: bearer access token + rotating refresh token per device. */
final class VisitorAuthController
{
    public function __construct(
        private readonly VisitorTokenIssuer $tokens,
        private readonly AuditLogger $audit,
    ) {}

    public function register(VisitorRegisterRequest $request): JsonResponse
    {
        $result = DB::transaction(function () use ($request): array {
            $visitor = Visitor::query()->create($request->safe()->only(['name', 'email', 'password', 'locale']));
            $this->audit->record('visitor.registered', $visitor, [], false, $visitor);

            return [$visitor, $this->tokens->signIn($visitor, (array) $request->validated('device', []))];
        });

        return response()->json([
            'data' => VisitorResource::make($result[0]->refresh())->resolve($request),
            'auth' => $result[1]['credentials'],
        ], 201);
    }

    public function login(VisitorLoginRequest $request): JsonResponse
    {
        $visitor = Visitor::query()->where('email', mb_strtolower(trim($request->string('email')->value())))->first();
        $password = $request->string('password')->value();

        // Always hash-check, so the response time does not reveal whether the account exists.
        $valid = Hash::check($password, $visitor?->password ?? self::dummyHash());

        if ($visitor === null || ! $valid) {
            if ($visitor !== null) {
                $this->audit->record('visitor.login_failed', $visitor, [], false, $visitor);
            }

            throw new DomainRuleViolation('invalid_credentials', 'Ongeldige aanmeldgegevens.', 401);
        }

        if (! $visitor->isActive()) {
            throw new DomainRuleViolation('account_disabled', 'Dit account is gedeactiveerd.', 403);
        }

        if (Hash::needsRehash($visitor->password)) {
            $visitor->forceFill(['password' => $password])->save();
        }

        $signIn = $this->tokens->signIn($visitor, (array) $request->validated('device', []));
        $this->audit->record('visitor.login', $visitor, ['device' => $signIn['device']->uuid, 'platform' => $signIn['device']->platform], false, $visitor);

        return response()->json([
            'data' => VisitorResource::make($visitor)->resolve($request),
            'auth' => $signIn['credentials'],
        ]);
    }

    /** Exchanges a refresh token for a new token pair (the refresh token rotates). */
    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate(['refresh_token' => ['required', 'string', 'size:64']]);

        return response()->json(['auth' => $this->tokens->refresh($data['refresh_token'])]);
    }

    /** Signs this installation out (access and refresh tokens stop working). */
    public function logout(Request $request): Response
    {
        /** @var VisitorDevice $device */
        $device = $request->attributes->get('visitor_device');
        /** @var Visitor $visitor */
        $visitor = $request->user();

        $this->tokens->revokeDevice($device->setRelation('visitor', $visitor));
        $this->audit->record('visitor.logout', $visitor, ['device' => $device->uuid], false, $visitor);

        return response()->noContent();
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(bin2hex(random_bytes(16)));
    }
}
