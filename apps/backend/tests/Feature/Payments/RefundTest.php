<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Wallet\Models\Purchase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\InteractsWithPayments;
use Tests\Support\FlakyPaymentProvider;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    private function buy(array $lines): string
    {
        return $this->asUser($this->member($this->org), 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => $lines], self::key())
            ->assertCreated()->json('data.id');
    }

    public function test_a_full_purchase_refund_is_a_counter_entry(): void
    {
        $this->topUpOnline(5000);
        $purchase = $this->buy([['description' => 'Burger', 'quantity' => 2, 'unit_price' => 900, 'vat_rate' => '12', 'deposit' => 50]]);
        $this->assertSame(3100, $this->available());
        $admin = $this->member($this->org);
        $key = self::key();

        $this->asUser($admin, 'POST', $this->eventUrl('purchases/'.$purchase.'/refunds'), ['reason' => 'Verkeerd besteld'], $key)
            ->assertCreated()->assertJsonPath('data.type', 'purchase')->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.amount', 1900);
        $this->asUser($admin, 'POST', $this->eventUrl('purchases/'.$purchase.'/refunds'), ['reason' => 'Verkeerd besteld'], $key)->assertOk();
        $this->asUser($admin, 'POST', $this->eventUrl('purchases/'.$purchase.'/refunds'), [], self::key())
            ->assertUnprocessable()->assertJsonPath('code', 'refund_exceeds_purchase');

        $this->assertSame(5000, $this->available());
        $sale = JournalEntry::acrossTenants()->where('type', 'sale')->sole();
        $reversal = JournalEntry::acrossTenants()->where('type', 'reversal')->sole();
        $this->assertSame($sale->id, $reversal->reverses_entry_id);
        $this->assertSame('user', $reversal->actor_type);
        $this->assertEquals(['2200' => 0, '2400' => 0, '4000' => 0], array_intersect_key($this->balances(), ['4000' => 1, '2400' => 1, '2200' => 1]));
        $this->assertSame('refunded', Purchase::acrossTenants()->sole()->status);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);

        // The original entry is untouched (immutable ledger).
        $this->assertSame($sale->hash, JournalEntry::acrossTenants()->whereKey($sale->id)->value('hash'));
    }

    public function test_partial_refunds_are_proportional_and_never_leave_a_cent_behind(): void
    {
        $this->topUpOnline(5000);
        $purchase = $this->buy([
            ['description' => 'Cocktail', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => '21', 'deposit' => 200],
            ['description' => 'Frisdrank', 'quantity' => 1, 'unit_price' => 333, 'vat_rate' => '6'],
        ]);
        $admin = $this->member($this->org);
        $url = $this->eventUrl('purchases/'.$purchase.'/refunds');

        $this->asUser($admin, 'POST', $url, ['amount' => 500], self::key())->assertCreated();
        $this->asUser($admin, 'POST', $url, ['amount' => 333], self::key())->assertCreated();
        $this->asUser($admin, 'POST', $url, ['amount' => 1000], self::key())->assertUnprocessable();
        $this->asUser($admin, 'POST', $url, [], self::key())->assertCreated()->assertJsonPath('data.amount', 700); // the rest

        $this->assertSame(5000, $this->available());
        $this->assertEquals(['2200' => 0, '2400' => 0, '4000' => 0], array_intersect_key($this->balances(), ['4000' => 1, '2400' => 1, '2200' => 1]));
        $this->assertSame(1533, Purchase::acrossTenants()->sole()->refunded_amount);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_the_visitor_gets_online_paid_credit_back_through_the_provider(): void
    {
        $this->topUpOnline(2000);
        $this->topUpOnline(3000);
        $this->buy([$this->sale(1000)]);
        $key = self::key();
        $url = self::API.'/visitor/wallets/'.$this->wallet->uuid.'/refunds';

        $refunds = $this->asVisitor($this->visitorToken, 'POST', $url, [], $key)->assertCreated()->json('data');

        // 4000 available: 3000 back on the newest payment, 1000 on the older one.
        $this->assertSame([[3000, 'succeeded'], [1000, 'succeeded']], array_map(fn ($r) => [$r['amount'], $r['status']], $refunds));
        $this->assertSame(0, $this->available());
        $this->assertSame([3000, 1000], PaymentIntent::acrossTenants()->orderByDesc('id')->pluck('refunded_amount')->all());

        $balances = $this->balances();
        $this->assertSame(0, $balances['2300']);
        $this->assertSame(1000, $balances['1100'], '5000 received − 4000 paid out');
        $this->assertSame(2, $this->entries('refund_reserved'));
        $this->assertSame(2, $this->entries('refund_paid'));

        // Retry with the same key: the same refund, nothing new at the provider or in the ledger.
        $again = $this->asVisitor($this->visitorToken, 'POST', $url, [], $key)->assertCreated()->json('data');
        $this->assertSame(array_column($refunds, 'id'), array_column($again, 'id'));
        $this->assertSame(2, Refund::acrossTenants()->count());

        $this->asVisitor($this->visitorToken, 'POST', $url, ['amount' => 1], self::key())->assertStatus(409)->assertJsonPath('code', 'insufficient_funds');
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_a_failed_refund_is_counter_booked_back_into_the_wallet(): void
    {
        $this->topUpOnline(2000);
        $admin = $this->member($this->org);

        // The sandbox declines refunds of an amount ending in 13 cents.
        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/refunds'), ['amount' => 1513, 'reason' => 'Vertrek'], self::key())
            ->assertCreated()->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.failure_code', 'sandbox_refund_declined');

        $this->assertSame(2000, $this->available());
        $this->assertSame(0, PaymentIntent::acrossTenants()->sole()->refunded_amount);
        $reserve = JournalEntry::acrossTenants()->where('type', 'refund_reserved')->sole();
        $this->assertSame($reserve->id, JournalEntry::acrossTenants()->where('type', 'reversal')->sole()->reverses_entry_id);
        $this->assertSame(0, $this->balances()['2300']);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);

        // A new attempt for another amount works.
        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/refunds'), ['amount' => 1500], self::key())
            ->assertCreated()->assertJsonPath('data.0.status', 'succeeded');
        $this->assertSame(500, $this->available());
    }

    public function test_cash_credit_is_not_refunded_online(): void
    {
        $admin = $this->member($this->org);
        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 2000, 'channel' => 'pos_cash'], self::key())->assertCreated();
        $this->topUpOnline(1000);

        $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/refunds', [], self::key())
            ->assertStatus(409)->assertJsonPath('code', 'refund_exceeds_online_payments');
        $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/refunds', ['amount' => 1000], self::key())->assertCreated();

        $this->assertSame(2000, $this->available());
        $this->assertSame(0, $this->entries('reversal'));
    }

    public function test_an_unreachable_provider_keeps_the_refund_pending_until_retried(): void
    {
        $this->topUpOnline(2500);
        $flaky = new FlakyPaymentProvider($this->sandbox(), ['refund']);
        app(PaymentProviderManager::class)->extend('sandbox', $flaky);

        $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/refunds', [], self::key())
            ->assertCreated()->assertJsonPath('data.0.status', 'pending');
        $this->assertSame(0, $this->available(), 'Reserved: cannot be spent meanwhile.');
        $this->assertSame(2500, $this->balances()['2300']);
        $this->assertSame(0, $this->reconcile()->discrepancy_count, '2300 equals the pending refunds.');

        $flaky->failing = [];
        $this->travel(2)->minutes();
        Artisan::call('eventos:finance:maintain');

        $this->assertSame('succeeded', Refund::acrossTenants()->sole()->status->value);
        $this->assertSame(0, $this->balances()['2300']);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }
}
