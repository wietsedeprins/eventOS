<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

class WalletBlockingTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    public function test_a_blocked_wallet_refuses_spending_top_ups_reservations_and_payouts(): void
    {
        $this->topUpOnline(5000);
        $pending = $this->startTopup(1000); // paid by the visitor while the wallet gets blocked
        $admin = $this->member($this->org);
        $purchase = $this->asUser($admin, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(500)]], self::key())->json('data.id');

        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/block'), ['reason' => 'Verdacht gebruik'])
            ->assertOk()->assertJsonPath('data.status', 'blocked')->assertJsonPath('data.blocked_reason', 'Verdacht gebruik');

        $blocked = fn ($response) => $response->assertStatus(409)->assertJsonPath('code', 'wallet_not_active');
        $blocked($this->asUser($admin, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(100)]], self::key()));
        $blocked($this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 1000, 'channel' => 'pos_cash'], self::key()));
        $blocked($this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/refunds'), [], self::key()));
        $blocked($this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/topups', ['amount' => 1000], self::key()));
        $blocked($this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/refunds', [], self::key()));
        $blocked($this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/reservations', ['amount' => 1000], self::key()));
        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/wallets/'.$this->wallet->uuid)->assertOk()->assertJsonPath('data.status', 'blocked');

        // Money the visitor already paid is still credited (frozen in the wallet), and a staff
        // correction of an earlier sale is still possible.
        $this->deliver($this->sandbox()->simulate($this->reference($pending), PaymentIntentStatus::Succeeded))->assertOk();
        $this->asUser($admin, 'POST', $this->eventUrl('purchases/'.$purchase.'/refunds'), [], self::key())->assertCreated();
        $this->assertSame(6000, $this->available());

        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/unblock'))->assertOk()->assertJsonPath('data.status', 'active');
        $this->asUser($admin, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(100)]], self::key())->assertCreated();
        $this->assertSame(5900, $this->available());

        $this->assertSame(['wallet.blocked', 'wallet.unblocked'], AuditLog::query()->whereIn('action', ['wallet.blocked', 'wallet.unblocked'])->orderBy('id')->pluck('action')->all());
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_blocking_needs_a_reason_and_the_manage_permission(): void
    {
        $admin = $this->member($this->org);
        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/block'), [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.Str::uuid().'/block'), ['reason' => 'test'])->assertNotFound();
    }
}
