<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet;

use EventOS\Modules\Wallet\Qr\QrCode;
use RuntimeException;

/**
 * Signs wallet snapshots with Ed25519 so the app can show the last known balance offline
 * and prove it came from the server: a locally altered snapshot fails verification.
 *
 * Key: EVENTOS_SNAPSHOT_SIGNING_KEY = base64 of a 32-byte seed (php artisan eventos:signing-key).
 * Outside production a key derived from APP_KEY is used when none is configured.
 */
final class SnapshotSigner
{
    public const ALGORITHM = 'Ed25519';

    private ?string $secretKey = null;

    public function sign(string $message): string
    {
        return QrCode::base64url(sodium_crypto_sign_detached($message, $this->secretKey()));
    }

    public function verify(string $message, string $signature): bool
    {
        $raw = QrCode::base64urlDecode($signature);

        return strlen($raw) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($raw, $message, $this->publicKey());
    }

    public function publicKey(): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->secretKey());
    }

    /** Short, stable identifier of the public key (lets the app pick the right key after rotation). */
    public function keyId(): string
    {
        return substr(hash('sha256', $this->publicKey()), 0, 16);
    }

    public static function generateSeed(): string
    {
        return base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES));
    }

    private function secretKey(): string
    {
        if ($this->secretKey !== null) {
            return $this->secretKey;
        }

        $configured = config('eventos.snapshot_signing_key');
        if (is_string($configured) && $configured !== '') {
            $seed = base64_decode($configured, true);
        } elseif (! app()->isProduction()) {
            $seed = hash('sha256', 'eventos-snapshot-signing|'.config('app.key'), true);
        } else {
            throw new RuntimeException('EVENTOS_SNAPSHOT_SIGNING_KEY is not configured.');
        }

        if (! is_string($seed) || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new RuntimeException('EVENTOS_SNAPSHOT_SIGNING_KEY must be base64 of 32 bytes.');
        }

        return $this->secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
    }
}
