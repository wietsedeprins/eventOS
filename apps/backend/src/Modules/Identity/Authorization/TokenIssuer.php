<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Authorization;

use EventOS\Modules\Identity\Models\User;

final class TokenIssuer
{
    /** @return array{token: string, token_type: string, expires_at: string} */
    public function issue(User $user, ?string $deviceName): array
    {
        $expiresAt = now()->addMinutes((int) config('eventos.token_ttl_minutes'));
        $token = $user->createToken(mb_substr($deviceName ?: 'api', 0, 100), ['*'], $expiresAt);

        $user->forceFill(['last_login_at' => now()])->save();

        return [
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601ZuluString(),
        ];
    }
}
