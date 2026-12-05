<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Authorization;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Identity\Models\VisitorRefreshToken;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Visitor App credentials: a short-lived Sanctum access token (ability "visitor") plus a
 * rotating refresh token, both bound to a VisitorDevice.
 *
 * Refresh rotation: every refresh returns a new pair and marks the old refresh token as
 * rotated. Presenting a rotated (or revoked) refresh token again means it was copied:
 * the whole device is revoked and the visitor must sign in again.
 */
final class VisitorTokenIssuer
{
    public const ABILITY = 'visitor';

    /**
     * @param  array{name?: string|null, platform?: string|null, app_version?: string|null}  $device
     * @return array{device: VisitorDevice, credentials: array<string, mixed>}
     */
    public function signIn(Visitor $visitor, array $device): array
    {
        return DB::transaction(function () use ($visitor, $device): array {
            $record = new VisitorDevice([
                'name' => mb_substr((string) ($device['name'] ?? '') ?: 'Visitor App', 0, 100),
                'platform' => in_array($device['platform'] ?? null, ['ios', 'android'], true) ? $device['platform'] : 'other',
                'app_version' => isset($device['app_version']) ? mb_substr((string) $device['app_version'], 0, 32) : null,
            ]);
            $record->visitor()->associate($visitor);
            $record->last_seen_at = now();
            $record->save();

            $visitor->forceFill(['last_login_at' => now()])->save();

            return ['device' => $record, 'credentials' => $this->issue($visitor, $record)];
        });
    }

    /** @return array<string, mixed> */
    public function refresh(string $plainRefreshToken): array
    {
        // The outcome is decided inside the transaction, but errors are thrown after it:
        // a reuse must revoke the device durably, not be rolled back with the exception.
        $outcome = DB::transaction(function () use ($plainRefreshToken): array|string {
            /** @var VisitorRefreshToken|null $token */
            $token = VisitorRefreshToken::query()
                ->where('token_hash', VisitorRefreshToken::hash($plainRefreshToken))
                ->lockForUpdate()
                ->first();

            if ($token === null) {
                return 'invalid';
            }

            $device = $token->device()->with('visitor')->firstOrFail();

            if ($token->rotated_at !== null || $token->revoked_at !== null) {
                // Replay of an old refresh token: assume theft, sign this installation out.
                $this->revokeDevice($device);

                return 'reused';
            }

            if ($device->isRevoked() || $token->expires_at->isPast() || ! $device->visitor->isActive()) {
                return 'invalid';
            }

            $token->forceFill(['rotated_at' => now()])->save();
            $device->forceFill(['last_seen_at' => now()])->save();

            return $this->issue($device->visitor, $device);
        });

        return match ($outcome) {
            'reused' => throw new DomainRuleViolation('refresh_token_reused', 'Je sessie is beëindigd om veiligheidsredenen. Meld je opnieuw aan.', 401),
            'invalid' => throw self::invalid(),
            default => $outcome,
        };
    }

    /** Signs one installation out: its access tokens and refresh tokens stop working. */
    public function revokeDevice(VisitorDevice $device): void
    {
        $device->forceFill(['revoked_at' => $device->revoked_at ?? now()])->save();
        $device->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $device->visitor->tokens()->where('name', $device->tokenName())->delete();
    }

    /** Signs every installation of a visitor out (password reset, account disabled), optionally except one. */
    public function revokeAll(Visitor $visitor, ?VisitorDevice $except = null): void
    {
        $visitor->devices()
            ->whereNull('revoked_at')
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except->id))
            ->get()
            ->each(fn (VisitorDevice $device) => $this->revokeDevice($device->setRelation('visitor', $visitor)));
    }

    /** @return array<string, mixed> */
    private function issue(Visitor $visitor, VisitorDevice $device): array
    {
        $accessExpires = now()->addMinutes((int) config('eventos.visitor.access_ttl_minutes'));
        $refreshExpires = now()->addDays((int) config('eventos.visitor.refresh_ttl_days'));

        // Only one access token per device is alive at a time.
        $visitor->tokens()->where('name', $device->tokenName())->delete();
        $access = $visitor->createToken($device->tokenName(), [self::ABILITY], $accessExpires);

        $refresh = Str::random(64);
        $device->refreshTokens()->create([
            'token_hash' => VisitorRefreshToken::hash($refresh),
            'expires_at' => $refreshExpires,
        ]);

        return [
            'token_type' => 'Bearer',
            'access_token' => $access->plainTextToken,
            'access_token_expires_at' => $accessExpires->toIso8601ZuluString(),
            'refresh_token' => $refresh,
            'refresh_token_expires_at' => $refreshExpires->toIso8601ZuluString(),
            'device_id' => $device->uuid,
        ];
    }

    private static function invalid(): DomainRuleViolation
    {
        return new DomainRuleViolation('invalid_refresh_token', 'Je sessie is verlopen. Meld je opnieuw aan.', 401);
    }
}
