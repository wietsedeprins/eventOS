<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Qr;

use EventOS\Modules\Wallet\Enums\MediumStatus;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletMedium;

/**
 * Resolves a scanned personal QR code to its wallet, inside the current tenant.
 * Used by POS/access control (next sprints) and by the tests of this sprint.
 */
final class QrCodeVerifier
{
    public function resolve(string $code, ?int $unixTime = null): ?Wallet
    {
        $parsed = QrCode::parse($code);
        if ($parsed === null) {
            return null;
        }

        // Tenant-scoped: a code of another organization resolves to nothing.
        $medium = WalletMedium::query()
            ->where('uuid', $parsed['medium'])
            ->where('type', WalletMedium::TYPE_QR)
            ->first();

        if ($medium === null || $medium->status !== MediumStatus::Active || $medium->secret_encrypted === null) {
            return null;
        }

        if (! QrCode::verify($code, $medium->uuid, $medium->secret_encrypted, $unixTime ?? time())) {
            return null;
        }

        $wallet = $medium->wallet;

        return $wallet !== null && $wallet->isActive() ? $wallet : null;
    }
}
