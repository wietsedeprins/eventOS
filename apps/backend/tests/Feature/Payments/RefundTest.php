<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Pos\Models\Sale;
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

    public function test_a_full_sale_refund_is_a_counter_entry(): void
    {
        $this->topUpOnline(5000);
        $purchase = $this->buy([$this->line(900, 2, '12', 50, 'Burger')]);
        $this->assertSame(3100, $this->available());
        $admin = $this->member($this->org);
        $key = self::key();

        $this->asUser($admin, 'POST', $this->eventUrl('sales/'.$purchase.'/refunds'), ['reason' => 'Verkeerd besteld'], $key)
            ->assertCreated()->assertJsonPath('data.refund.type', 'sale')->assertJsonPath('data.refund.status', 'succeeded')->assertJsonPath('data.refund.amount', 1900)
            ->assertJsonPath('data.sale.status', 'refunded')->assertJsonPath('data.sale.items.0.refunded_quantity', 2);
        $this->asUser($admin, 'POST', $this->eventUrl('sales/'.$purchase.'/refunds'), ['reason' => 'Verkeerd besteld'], $key)->assertOk();
        $this->asUser($admin, 'POST', $this->eventUrl('sales/'.$purchase.'/refunds'), [], self::key())
            ->assertStatus(409)->assertJsonPath('code', 'sale_already_refunded');

        $this->assertSame(5000, $this->available());
        $sale = JournalEntry::acrossTenants()->where('type', 'sale')->sole();
        $reversal = JournalEntry::acrossTenants()->where('type', 'reversal')->sole();
        $this->assertSame($sale->id, $reversal->reverses_entry_id);
        $this->assertSame('user', $reversal->actor_type);
        $this->assertEquals(['2200' => 0, '2400' => 0, '4000' => 0], array_intersect_key($this->balances(), ['4000' => 1, '2400' => 1, '2200' => 1]));
        $this->assertSame('refunded', Sale::acrossTenants()->sole()->status->value);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);

        // The original entry is untouched (immutable ledger).
        $this->assertSame($sale->hash, JournalEntry::acrossTenants()->whereKey($sale->id)->value('hash'));
    }

    public function test_refunds_per_line_never_leave_a_cent_behind(): void
    {
        $this->topUpOnline(5000);
        $sale = $this->buy([
            $this->line(1000, 3, '21', 200, 'Cocktail'),   // 3600, btw 3000 × 21/121 = 520,66 → 521
            $this->line(333, 1, '6', 0, 'Frisdrank'),      // 333, btw 18,85 → 19
        ]);
        $admin = $this->member($this->org);
        $url = $this->eventUrl('sales/'.$sale.'/refunds');

        // One cocktail: 1000 + 200 statiegeld, btw of one unit 173,55 → 174.
        $this->asUser($admin, 'POST', $url, ['items' => [['line' => 1, 'quantity' => 1]]], self::key())
            ->assertCreated()->assertJsonPath('data.refund.amount', 1200)->assertJsonPath('data.sale.status', 'partially_refunded');
        $this->assertSame(521 + 19 - 174, $this->balances()['2400']);
        $this->asUser($admin, 'POST', $url, ['items' => [['line' => 2, 'quantity' => 1]]], self::key())->assertCreated()->assertJsonPath('data.refund.amount', 333);
        $this->asUser($admin, 'POST', $url, ['items' => [['line' => 1, 'quantity' => 5]]], self::key())->assertUnprocessable()->assertJsonPath('code', 'refund_exceeds_line');
        $this->asUser($admin, 'POST', $url, ['items' => [['line' => 9, 'quantity' => 1]]], self::key())->assertUnprocessable()->assertJsonPath('code', 'unknown_line');
        $this->asUser($admin, 'POST', $url, [], self::key())->assertCreated()->assertJsonPath('data.refund.amount', 2400)  // the rest
            ->assertJsonPath('data.sale.status', 'refunded')->assertJsonPath('data.sale.refunded_amount', 3933);

        $this->assertSame(5000, $this->available());
        $this->assertEquals(['2200' => 0, '2400' => 0, '4000' => 0], array_intersect_key($this->balances(), ['4000' => 1, '2400' => 1, '2200' => 1]));
        $this->assertSame(3933, Sale::acrossTenants()->sole()->refunded_amount);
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
