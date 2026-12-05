<?php

namespace Tests\Feature;

use EventOS\Modules\Wallet\Qr\QrCode;
use EventOS\Modules\Wallet\SnapshotSigner;
use Tests\TestCase;

/** The backend and the visitor app must agree on QR codes and snapshot signatures. */
class SharedTestVectorsTest extends TestCase
{
    protected bool $seed = false;

    private const DOCS = __DIR__.'/../../../../docs/test-vectors/';

    private const APP = __DIR__.'/../../../visitor-app/test/fixtures/';

    public function test_the_app_uses_the_same_vectors_as_the_backend(): void
    {
        foreach (['qr-eos1.json', 'snapshot-ed25519.json'] as $file) {
            $this->assertFileEquals(self::DOCS.$file, self::APP.$file, "{$file} differs between docs/test-vectors and the visitor app fixtures");
        }
    }

    public function test_the_snapshot_signer_reproduces_the_vector(): void
    {
        $vector = json_decode((string) file_get_contents(self::DOCS.'snapshot-ed25519.json'), true);
        config(['eventos.snapshot_signing_key' => base64_encode(implode('', array_map('chr', range(0, 31))))]);
        $signer = new SnapshotSigner;

        $this->assertSame($vector['public_key'], QrCode::base64url($signer->publicKey()));
        $this->assertSame($vector['key_id'], $signer->keyId());
        $this->assertSame($vector['signature'], $signer->sign($vector['data']));
        $this->assertTrue($signer->verify($vector['data'], $vector['signature']));
        $this->assertFalse($signer->verify(str_replace('3200', '3201', $vector['data']), $vector['signature']));
    }
}
