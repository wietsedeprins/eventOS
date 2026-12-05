<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Resources;

use EventOS\Modules\Wallet\Models\WalletMedium;
use EventOS\Modules\Wallet\Qr\QrCode;

final class QrMediumResource
{
    /** @return array<string, mixed>|null Never contains the secret. */
    public static function summary(?WalletMedium $medium): ?array
    {
        if ($medium === null) {
            return null;
        }

        return [
            'id' => $medium->uuid,
            'status' => $medium->status->value,
            'blocked_reason' => $medium->blocked_reason,
            'linked_at' => $medium->linked_at->toIso8601ZuluString(),
            'blocked_at' => $medium->blocked_at?->toIso8601ZuluString(),
            'replaced_at' => $medium->replaced_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Response of issue/renew: the only moment the secret leaves the server.
     *
     * @return array<string, mixed>
     */
    public static function withSecret(WalletMedium $medium, string $secret): array
    {
        return [
            ...self::summary($medium),
            'secret' => $secret,
            'format' => QrCode::VERSION,
            'algorithm' => 'HMAC-SHA256',
            'step_seconds' => QrCode::STEP_SECONDS,
            'mac_bytes' => 16,
        ];
    }
}
