<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Payments\Models\FinancialDiscrepancy;
use EventOS\Modules\Wallet\Models\WalletAccount;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/** eventos:finance:reconcile – checks and registers, never contacts a provider, never corrects. */
class ReconcileCommandTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    public function test_it_reconciles_every_organization_without_contacting_a_provider(): void
    {
        $this->topUpOnline(2000);
        $this->startTopup(500); // an open payment the maintenance command would check at the provider
        DB::table('payment_intents')->update(['expires_at' => now()->subHour()]);

        $open = DB::table('payment_intents')->whereIn('status', ['created', 'pending'])->pluck('status', 'uuid')->all();
        $this->assertCount(1, $open);

        $this->artisan('eventos:finance:reconcile', ['--json' => true, '--fail-on-discrepancies' => true])->assertSuccessful();
        $this->assertSame(0, FinancialDiscrepancy::acrossTenants()->count());
        $this->assertSame(2000, $this->available());
        // Untouched: closing it needs the provider, which only eventos:finance:maintain asks.
        $this->assertSame($open, DB::table('payment_intents')->whereIn('status', ['created', 'pending'])->pluck('status', 'uuid')->all());
    }

    public function test_a_difference_is_registered_and_never_corrected(): void
    {
        $this->topUpOnline(2000);
        WalletAccount::acrossTenants()->where('wallet_id', $this->wallet->id)->where('type', WalletAccount::AVAILABLE)->update(['balance' => 2500]);

        $this->artisan('eventos:finance:reconcile')->assertSuccessful();
        $this->artisan('eventos:finance:reconcile', ['--organization' => $this->org->uuid, '--fail-on-discrepancies' => true])->assertFailed();

        $this->assertSame(1, FinancialDiscrepancy::acrossTenants()->where('status', 'open')->count());
        $this->assertSame(2500, $this->available(), 'the projection is left as found: correction is a human, audited step');
    }
}
