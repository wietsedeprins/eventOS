<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Wallet\Qr\QrCode;
use EventOS\Modules\Wallet\SnapshotSigner;
use Illuminate\Http\JsonResponse;

/** Public key(s) the visitor app uses to verify signed wallet snapshots. */
final class PublicKeyController
{
    public function __invoke(SnapshotSigner $signer): JsonResponse
    {
        return response()->json(['data' => [[
            'key_id' => $signer->keyId(),
            'algorithm' => SnapshotSigner::ALGORITHM,
            'public_key' => QrCode::base64url($signer->publicKey()),
            'use' => 'wallet_snapshot',
        ]]])->header('Cache-Control', 'public, max-age=3600');
    }
}
