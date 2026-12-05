<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet;

use EventOS\Modules\Wallet\Models\Wallet;

/**
 * Signed, read-only statement of a wallet's balance at a moment in time.
 *
 * `data` is the exact JSON text that was signed; the app verifies the signature over these
 * bytes before parsing, stores the snapshot as-is and never edits the amounts in it.
 */
final class WalletSnapshot
{
    public function __construct(private readonly SnapshotSigner $signer) {}

    /** @return array{data: string, signature: string, key_id: string, algorithm: string} */
    public function for(Wallet $wallet): array
    {
        $balance = $wallet->balance;

        $data = json_encode([
            'v' => 1,
            'wallet_id' => $wallet->uuid,
            'event_id' => $wallet->event->uuid,
            'currency' => $wallet->currency,
            'status' => $wallet->status->value,
            'available' => $balance->balance ?? 0,
            'reserved_offline' => $balance->pending_offline ?? 0,
            'version' => $balance->version ?? 0,
            'issued_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [
            'data' => $data,
            'signature' => $this->signer->sign($data),
            'key_id' => $this->signer->keyId(),
            'algorithm' => SnapshotSigner::ALGORITHM,
        ];
    }
}
