<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Payments\Models\PaymentWebhook;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    private function activity(): void
    {
        $admin = $this->member($this->org);
        $this->topUpOnline(5000);
        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 2000, 'channel' => 'pos_cash'], self::key())->assertCreated();
        $purchase = $this->asUser($admin, 'POST', $this->salesUrl(), ['wallet' => $this->wallet->uuid, 'items' => [
            $this->line(350, 4, '21', 100, 'Pils'),
            $this->line(450, 1, '6', 0, 'Frietjes'),
        ]], self::key())->assertCreated()->json('data.id');
        $this->asUser($admin, 'POST', $this->eventUrl('sales/'.$purchase.'/refunds'), ['items' => [['line' => 2, 'quantity' => 1]]], self::key())->assertCreated();
        $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/reservations', ['amount' => 1000], self::key())->assertCreated();
        $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/refunds', ['amount' => 1500], self::key())->assertCreated();
    }

    public function test_after_mixed_activity_everything_reconciles_and_the_report_adds_up(): void
    {
        $this->activity();
        $admin = $this->member($this->org);

        $run = $this->asUser($admin, 'POST', $this->orgUrl($this->org, 'finance/reconciliations'))->assertCreated()
            ->assertJsonPath('data.status', 'balanced')->assertJsonPath('data.discrepancy_count', 0)->json('data');
        $this->asUser($admin, 'GET', $this->orgUrl($this->org, 'finance/reconciliations/'.$run['id']))->assertOk()->assertJsonPath('data.discrepancies', []);
        $this->asUser($admin, 'GET', $this->orgUrl($this->org, 'finance/reconciliations'))->assertOk()->assertJsonPath('data.0.id', $run['id']);

        $report = $this->asUser($admin, 'GET', $this->eventUrl('finance/report'))->assertOk()->json('data');
        // 5000 online + 2000 cash − 2250 sale (1400 + 400 deposit + 450) + 450 refunded − 1500 paid out
        $this->assertSame(3700, $report['wallets']['outstanding_credit']);
        $this->assertSame(1000, $report['wallets']['reserved_offline']);
        $this->assertSame(2700, $report['wallets']['available']);
        $this->assertSame(2250, $report['sales']['gross']);
        $this->assertSame(450, $report['sales']['refunded']);
        $this->assertSame(7000, $report['topups']['total']);
        $this->assertSame(3500, $report['ledger']['psp_clearing']); // 5000 − 1500
        $this->assertSame(2000, $report['ledger']['cash']);
        $this->assertSame(400, $report['ledger']['deposit_liability']); // the refunded fries carried no deposit
        $this->assertSame([['name' => 'Bar', 'count' => 1, 'gross' => 2250, 'refunded' => 450, 'net' => 1800]], array_map(fn ($p) => array_intersect_key($p, array_flip(['name', 'count', 'gross', 'refunded', 'net'])), $report['sales']['by_point_of_sale']));
        $this->assertSame([4, 0], array_column($report['sales']['top_products'], 'quantity'));
        $this->assertEquals(['6' => 25, '21' => 243], array_column($report['sales']['vat_by_rate'], 'vat', 'rate'));
        $this->assertSame(0, array_sum(array_map(fn ($a) => $a['type'] === 'asset' || $a['type'] === 'expense' ? $a['balance'] : -$a['balance'], $report['ledger']['accounts'])), 'Assets = liabilities + revenue.');
    }

    public function test_a_tampered_projection_is_detected(): void
    {
        $this->activity();

        // Someone edits a balance directly in the database (bypassing the ledger).
        DB::table('wallet_accounts')->where('wallet_id', $this->wallet->id)->where('type', 'available')->increment('balance', 10000);

        $run = $this->reconcile();
        $this->assertSame('discrepancies', $run->status);
        $this->assertSame(['wallet_projection'], array_values(array_unique(array_column($run->discrepancies, 'check'))));
    }

    public function test_the_ledger_and_wallet_sub_ledger_refuse_changes(): void
    {
        $this->topUpOnline(1000);

        foreach (['journal_entries', 'ledger_postings', 'wallet_ledger'] as $table) {
            try {
                DB::table($table)->limit(1)->update(['id' => DB::raw('id')]);
                $this->fail("{$table} accepted an UPDATE.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
            try {
                DB::table($table)->limit(1)->delete();
                $this->fail("{$table} accepted a DELETE.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        // A negative wallet balance is refused by the database itself.
        $this->expectException(QueryException::class);
        DB::table('wallet_accounts')->where('wallet_id', $this->wallet->id)->where('type', 'available')->update(['balance' => -1]);
    }

    public function test_webhooks_for_unknown_payments_are_ignored_and_failures_are_reported(): void
    {
        $this->deliver($this->sandbox()->signedEvent('payment.succeeded', ['reference' => 'sbx_pay_doesnotexist000000', 'status' => 'succeeded', 'amount' => 100, 'currency' => 'EUR']))
            ->assertOk()->assertJsonPath('result', 'unknown_payment');
        $this->deliver($this->sandbox()->signedEvent('customer.updated', ['id' => 'x']))->assertOk()->assertJsonPath('result', 'unsupported_event_type');
        $this->assertSame(2, PaymentWebhook::query()->where('status', 'ignored')->count());
        $this->assertSame(0, $this->entries());

        Artisan::call('eventos:finance:maintain', ['--reconcile' => true]);
        $this->assertStringContainsString('reconciliations: 1', Artisan::output());
    }
}
