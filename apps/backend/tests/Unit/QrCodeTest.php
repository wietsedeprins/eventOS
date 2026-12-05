<?php

namespace Tests\Unit;

use EventOS\Modules\Wallet\Qr\QrCode;
use PHPUnit\Framework\TestCase;

class QrCodeTest extends TestCase
{
    /** @return array<string, mixed> */
    private function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../../../docs/test-vectors/qr-eos1.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_codes_match_the_shared_test_vectors(): void
    {
        $v = $this->vectors();
        foreach ($v['vectors'] as $vector) {
            $this->assertSame($vector['code'], QrCode::generate($v['medium_id'], $v['secret'], $vector['step']));
        }
    }

    public function test_a_code_is_valid_for_one_step_of_clock_skew_only(): void
    {
        $v = $this->vectors();
        $code = QrCode::generate($v['medium_id'], $v['secret'], 58_000_000);
        $t = 58_000_000 * 30;

        $this->assertTrue(QrCode::verify($code, $v['medium_id'], $v['secret'], $t + 10));
        $this->assertTrue(QrCode::verify($code, $v['medium_id'], $v['secret'], $t + 30));
        $this->assertTrue(QrCode::verify($code, $v['medium_id'], $v['secret'], $t - 30));
        $this->assertFalse(QrCode::verify($code, $v['medium_id'], $v['secret'], $t + 60));
        $this->assertFalse(QrCode::verify($code, $v['medium_id'], $v['secret'], $t - 31));
    }

    public function test_tampered_or_foreign_codes_are_refused(): void
    {
        $v = $this->vectors();
        $t = 58_000_000 * 30;
        $code = QrCode::generate($v['medium_id'], $v['secret'], 58_000_000);

        $this->assertFalse(QrCode::verify($code, $v['medium_id'], QrCode::newSecret(), $t));
        $this->assertFalse(QrCode::verify($code, '01a242ff-0000-7d81-8608-9645757acc8d', $v['secret'], $t));
        $this->assertFalse(QrCode::verify(substr($code, 0, -1).'A', $v['medium_id'], $v['secret'], $t));
        $this->assertFalse(QrCode::verify('EOS1:x:1:abc', $v['medium_id'], $v['secret'], $t));
        $this->assertNull(QrCode::parse(''));
    }
}
