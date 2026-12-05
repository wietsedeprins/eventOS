<?php

namespace Tests\Feature\Visitor;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Models\WalletMedium;
use EventOS\Modules\Wallet\Qr\QrCode;
use EventOS\Modules\Wallet\Qr\QrCodeVerifier;
use Tests\Concerns\InteractsWithVisitors;
use Tests\TestCase;

class QrCodeManagementTest extends TestCase
{
    use InteractsWithVisitors;

    /** @return array{org: Organization, token: string, wallet: string} */
    private function setUpWallet(): array
    {
        $org = $this->organization();
        $event = $this->event($org, [], EventStatus::Published);
        $token = $this->visitorSession()['auth']['access_token'];
        $wallet = $this->asVisitor($token, 'POST', self::API.'/visitor/events/'.$event->uuid.'/wallet')->json('data.id');

        return ['org' => $org, 'token' => $token, 'wallet' => $wallet];
    }

    private function resolve(Organization $org, string $code): ?string
    {
        return $this->tenant()->runAs($org, fn () => app(QrCodeVerifier::class)->resolve($code)?->uuid);
    }

    public function test_issuing_returns_the_secret_once_and_stores_it_encrypted(): void
    {
        ['org' => $org, 'token' => $token, 'wallet' => $wallet] = $this->setUpWallet();

        $qr = $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr')->assertCreated()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.format', 'EOS1')->assertJsonPath('data.step_seconds', 30)
            ->json('data');

        $this->assertNotEmpty($qr['secret']);
        $raw = WalletMedium::acrossTenants()->where('uuid', $qr['id'])->toBase()->value('secret_encrypted');
        $this->assertStringNotContainsString($qr['secret'], (string) $raw);

        // The status endpoint and the wallet never expose the secret again.
        $this->asVisitor($token, 'GET', self::API.'/visitor/wallets/'.$wallet.'/qr')->assertOk()
            ->assertJsonPath('data.id', $qr['id'])->assertJsonMissingPath('data.secret');
        $this->asVisitor($token, 'GET', self::API.'/visitor/wallets/'.$wallet)->assertJsonPath('data.qr.id', $qr['id'])->assertJsonMissingPath('data.qr.secret');

        // A code generated like the app does resolves to the wallet.
        $code = QrCode::generate($qr['id'], $qr['secret'], QrCode::step(time()));
        $this->assertSame($wallet, $this->resolve($org, $code));
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'wallet.qr_issued', 'actor_type' => 'visitor', 'organization_id' => $org->id]);
    }

    public function test_renewing_invalidates_the_previous_code(): void
    {
        ['org' => $org, 'token' => $token, 'wallet' => $wallet] = $this->setUpWallet();
        $old = $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr')->json('data');
        $new = $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr')->assertCreated()->json('data');

        $this->assertNotSame($old['id'], $new['id']);
        $this->assertNull($this->resolve($org, QrCode::generate($old['id'], $old['secret'], QrCode::step(time()))));
        $this->assertSame($wallet, $this->resolve($org, QrCode::generate($new['id'], $new['secret'], QrCode::step(time()))));
        $this->assertSame('replaced', WalletMedium::acrossTenants()->where('uuid', $old['id'])->toBase()->value('status'));
        $this->assertSame(1, WalletMedium::acrossTenants()->where('status', 'active')->count());
    }

    public function test_a_lost_code_can_be_blocked_from_another_device_and_replaced(): void
    {
        ['org' => $org, 'token' => $token, 'wallet' => $wallet] = $this->setUpWallet();
        $qr = $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr')->json('data');

        $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr/block', ['reason' => 'stuk'])->assertUnprocessable();
        $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr/block', ['reason' => 'lost'])->assertOk()
            ->assertJsonPath('data.status', 'blocked')->assertJsonPath('data.blocked_reason', 'lost');

        $this->assertNull($this->resolve($org, QrCode::generate($qr['id'], $qr['secret'], QrCode::step(time()))));
        $this->asVisitor($token, 'GET', self::API.'/visitor/wallets/'.$wallet.'/qr')->assertOk()->assertJsonPath('data', null);
        $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr/block', ['reason' => 'lost'])->assertConflict()->assertJsonPath('code', 'no_active_qr');
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'wallet.qr_blocked']);

        $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr')->assertCreated();
    }

    public function test_a_code_never_resolves_inside_another_organization(): void
    {
        ['token' => $token, 'wallet' => $wallet] = $this->setUpWallet();
        $qr = $this->asVisitor($token, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr')->json('data');

        $this->assertNull($this->resolve($this->organization(), QrCode::generate($qr['id'], $qr['secret'], QrCode::step(time()))));
    }
}
