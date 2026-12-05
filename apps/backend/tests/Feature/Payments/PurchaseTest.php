<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Ledger\Models\LedgerPosting;
use EventOS\Modules\Wallet\Actions\RecordPurchase;
use EventOS\Modules\Wallet\Models\Purchase;
use EventOS\Modules\Wallet\Qr\QrCode;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    public function test_a_purchase_books_revenue_vat_and_deposits_from_the_wallet(): void
    {
        $this->topUpOnline(5000);
        $cashier = $this->member($this->org);

        $response = $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), [
            'wallet' => $this->wallet->uuid,
            'point_of_sale' => 'Bar 1',
            'lines' => [
                ['description' => 'Pils', 'quantity' => 3, 'unit_price' => 350, 'vat_rate' => '21', 'deposit' => 100],
                ['description' => 'Water', 'quantity' => 1, 'unit_price' => 250, 'vat_rate' => '6'],
            ],
        ], self::key())->assertCreated();

        // 3 × 3,50 = 10,50 (btw 21%: 1,82) + water 2,50 (btw 6%: 0,14) + statiegeld 3 × 1,00
        $response->assertJsonPath('data.amount', 1600)->assertJsonPath('data.vat_amount', 196)->assertJsonPath('data.deposit_amount', 300);
        $this->assertSame(3400, $this->available());

        $balances = $this->balances();
        $this->assertSame(1104, $balances['4000']);
        $this->assertSame(196, $balances['2400']);
        $this->assertSame(300, $balances['2200']);
        $this->assertSame(3400, $balances['2100']);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_vat_is_rounded_half_to_even(): void
    {
        $this->assertSame(2, RecordPurchase::roundHalfEven(5, 2));   // 2,5 → 2
        $this->assertSame(4, RecordPurchase::roundHalfEven(7, 2));   // 3,5 → 4
        $this->assertSame(0, RecordPurchase::roundHalfEven(1, 3));
        // 1,21 incl. 21% btw → btw 0,21; 1,00 incl. 6% → 0,0566 → 6 cent
        $this->assertSame(21, RecordPurchase::compute([['description' => 'x', 'quantity' => 1, 'unit_price' => 121, 'vat_rate' => '21']])['vat']);
        $this->assertSame(6, RecordPurchase::compute([['description' => 'x', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => '6']])['vat']);
    }

    public function test_the_same_purchase_is_never_booked_twice(): void
    {
        $this->topUpOnline(5000);
        $cashier = $this->member($this->org);
        $key = self::key();
        $body = ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(800)]];

        $id = $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), $body, $key)->assertCreated()->json('data.id');
        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), $body, $key)->assertOk()->assertJsonPath('data.id', $id);
        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(900)]], $key)
            ->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), $body)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(4200, $this->available());
        $this->assertSame(1, Purchase::acrossTenants()->count());
        $this->assertSame(1, $this->entries('sale'));
    }

    public function test_insufficient_balance_refuses_the_purchase_and_books_nothing(): void
    {
        $this->topUpOnline(1000);
        $cashier = $this->member($this->org);

        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(1001)]], self::key())
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_funds');

        $this->assertSame(1000, $this->available());
        $this->assertSame(0, $this->entries('sale'));
        $this->assertSame(0, Purchase::acrossTenants()->count());

        // Exactly the balance is fine; then the wallet is empty.
        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(1000)]], self::key())->assertCreated();
        $this->assertSame(0, $this->available());
        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(1)]], self::key())->assertStatus(409);
    }

    public function test_a_wallet_can_pay_with_its_rotating_qr_code(): void
    {
        $this->topUpOnline(3000);
        $secret = $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/qr')->assertCreated()->json('data');
        $code = QrCode::generate($secret['id'], $secret['secret'], QrCode::step(time()));
        $cashier = $this->member($this->org);

        $this->asUser($cashier, 'POST', $this->eventUrl('wallets/lookup'), ['qr' => $code])->assertOk()->assertJsonPath('data.id', $this->wallet->uuid)
            ->assertJsonPath('data.balance.available', 3000)->assertJsonMissingPath('data.visitor');
        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), ['qr' => $code, 'lines' => [$this->sale(500)]], self::key())->assertCreated();
        $this->asUser($cashier, 'POST', $this->eventUrl('purchases'), ['qr' => 'EOS1:garbage', 'lines' => [$this->sale(500)]], self::key())->assertUnprocessable();

        $this->assertSame(2500, $this->available());
    }

    public function test_cash_and_card_top_ups_at_the_register(): void
    {
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $staff, SystemRoles::EVENT_STAFF);
        $key = self::key();

        $this->asUser($staff, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 2000, 'channel' => 'pos_cash'], $key)
            ->assertCreated()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.channel', 'pos_cash');
        $this->asUser($staff, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 2000, 'channel' => 'pos_cash'], $key)->assertOk();
        $this->asUser($staff, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 1500, 'channel' => 'pos_card'], self::key())->assertCreated();

        $this->assertSame(3500, $this->available());
        $balances = $this->balances();
        $this->assertSame(2000, $balances['1200']);
        $this->assertSame(1500, $balances['1110']);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_permissions_staff_sell_and_top_up_but_cannot_refund_block_or_see_finance(): void
    {
        $this->topUpOnline(5000);
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $staff, SystemRoles::EVENT_STAFF);
        $outsider = $this->member($this->org, SystemRoles::STAFF); // not assigned to the event

        $purchase = $this->asUser($staff, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(500)]], self::key())
            ->assertCreated()->json('data.id');

        $this->asUser($staff, 'POST', $this->eventUrl('purchases/'.$purchase.'/refunds'), [], self::key())->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/block'), ['reason' => 'fraude'])->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/refunds'), [], self::key())->assertForbidden();
        $this->asUser($staff, 'GET', $this->eventUrl('finance/report'))->assertForbidden();
        $this->asUser($staff, 'GET', $this->eventUrl('wallets'))->assertForbidden();
        $this->asUser($staff, 'GET', $this->orgUrl($this->org, 'finance/reconciliations'))->assertForbidden();

        $this->asUser($outsider, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(500)]], self::key())->assertForbidden();
        $this->asUser($outsider, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 500, 'channel' => 'pos_cash'], self::key())->assertForbidden();

        $manager = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $manager, SystemRoles::EVENT_EVENT_MANAGER);
        $this->asUser($manager, 'GET', $this->eventUrl('finance/report'))->assertOk()->assertJsonPath('data.sales.gross', 500);
        $this->asUser($manager, 'GET', $this->eventUrl('wallets'))->assertOk()->assertJsonPath('data.0.id', $this->wallet->uuid);

        $this->assertSame(4500, $this->available());
    }

    public function test_tenant_boundaries_another_organization_never_reaches_these_wallets(): void
    {
        $this->topUpOnline(5000);
        $other = $this->organization();
        $otherAdmin = $this->member($other);
        $otherEvent = $this->event($other, [], EventStatus::Live);
        $admin = $this->member($this->org);
        $purchase = $this->asUser($admin, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(500)]], self::key())->json('data.id');

        // Through the other organization's own URL space: our wallet and purchase do not exist there.
        $theirs = fn (string $path) => $this->eventUrl($path, $otherEvent);
        $this->asUser($otherAdmin, 'GET', $theirs('wallets/'.$this->wallet->uuid))->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(100)]], self::key())->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 500, 'channel' => 'pos_cash'], self::key())->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('purchases/'.$purchase.'/refunds'), [], self::key())->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('wallets/'.$this->wallet->uuid.'/block'), ['reason' => 'overname'])->assertNotFound();

        // Through our URL space: not a member → 404 (existence is not revealed).
        foreach (['wallets', 'purchases', 'refunds', 'finance/report', 'wallets/'.$this->wallet->uuid, 'wallets/'.$this->wallet->uuid.'/transactions'] as $path) {
            $this->asUser($otherAdmin, 'GET', $this->eventUrl($path))->assertNotFound();
        }
        $this->asUser($otherAdmin, 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(100)]], self::key())->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $this->eventUrl('purchases/'.$purchase.'/refunds'), [], self::key())->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $this->orgUrl($this->org, 'finance/reconciliations'))->assertNotFound();

        // A wallet of another event of the same organization is not found under this event.
        $secondEvent = $this->event($this->org, [], EventStatus::Live);
        $this->asUser($admin, 'GET', $this->eventUrl('wallets/'.$this->wallet->uuid, $secondEvent))->assertNotFound();
        $this->asUser($admin, 'POST', $this->eventUrl('purchases', $secondEvent), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(100)]], self::key())->assertNotFound();

        $this->assertSame(4500, $this->available());
        $this->assertSame(1, $this->entries('sale'));
        $this->assertSame(0, LedgerPosting::acrossTenants()->where('organization_id', $other->id)->count());
    }
}
