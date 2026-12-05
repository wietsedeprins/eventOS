<?php

namespace Tests\Feature;

use EventOS\Modules\Edge\Support\Es256;
use EventOS\Modules\Edge\Support\OfflineRecord;
use EventOS\Modules\Pos\Support\SaleCalculator;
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

    public function test_offline_v2_records_verify_in_both_directions(): void
    {
        $v = json_decode((string) file_get_contents(self::DOCS.'offline-v2.json'), true);
        $record = OfflineRecord::parse($v['record']);
        $this->assertNotNull($record);

        $this->assertTrue(Es256::verify($record->devicePayload, $record->deviceSignature, $v['device_public_key']));
        $this->assertTrue(Es256::verify($record->serverPayload, $record->serverSignature, $v['server_public_key']));
        $this->assertFalse(Es256::verify($record->devicePayload, $record->deviceSignature, $v['server_public_key']));
        // Signed by the Dart implementation (packages/dart-offline).
        $this->assertTrue(Es256::verify($v['dart_signed']['message'], $v['dart_signed']['signature'], $v['dart_signed']['public_key']));
        $this->assertFalse(Es256::verify($v['dart_signed']['message'].' ', $v['dart_signed']['signature'], $v['dart_signed']['public_key']));

        $this->assertSame($v['request_hash'], $record->requestHash());
        $this->assertSame($v['record_hash'], $record->recordHash());
        $this->assertSame($record->devicePayload, json_encode($record->device, JSON_UNESCAPED_SLASHES), 'PHP re-encodes the Dart/PHP payload identically');

        $totals = SaleCalculator::compute(array_map(fn (array $l) => ['description' => 'x', 'quantity' => $l['qty'], 'unit_price' => $l['unit'], 'vat_rate' => $l['vat'], 'deposit' => $l['deposit']], $record->device['lines']));
        $this->assertSame($v['totals'], ['amount' => $totals['amount'], 'net' => $totals['net'], 'vat' => $totals['vat'], 'deposit' => $totals['deposit']]);
        $this->assertTrue(QrCode::verify($record->device['qr'], $v['qr']['medium'], $v['qr']['secret'], $v['qr']['unix_time']));
    }
}
