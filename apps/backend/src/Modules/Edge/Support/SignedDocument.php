<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Support;

use EventOS\Modules\Wallet\SnapshotSigner;

/**
 * Cloud → local server documents (config, allocation grants), signed with the platform's
 * Ed25519 key. `data` is the exact JSON text that was signed; the local server verifies the
 * signature over these bytes (key pinned at enrollment) before parsing.
 */
final class SignedDocument
{
    public function __construct(private readonly SnapshotSigner $signer) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{data: string, signature: string, key_id: string, algorithm: string}
     */
    public function sign(array $payload): array
    {
        $data = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            'data' => $data,
            'signature' => $this->signer->sign($data),
            'key_id' => $this->signer->keyId(),
            'algorithm' => SnapshotSigner::ALGORITHM,
        ];
    }

    public function publicKey(): string
    {
        return base64_encode($this->signer->publicKey());
    }

    public function keyId(): string
    {
        return $this->signer->keyId();
    }
}
