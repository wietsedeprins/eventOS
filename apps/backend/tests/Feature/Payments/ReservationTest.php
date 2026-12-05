<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Wallet\Models\WalletReservation;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/** Offline budgets: credit moved to offline_reserved and back (no offline settlement yet). */
class ReservationTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    public function test_a_reservation_moves_credit_to_the_offline_budget_and_back(): void
    {
        $this->topUpOnline(5000);
        $url = self::API.'/visitor/wallets/'.$this->wallet->uuid.'/reservations';
        $key = self::key();

        $id = $this->asVisitor($this->visitorToken, 'POST', $url, ['amount' => 2000], $key)->assertCreated()->assertJsonPath('data.status', 'active')->json('data.id');
        $this->asVisitor($this->visitorToken, 'POST', $url, ['amount' => 2000], $key)->assertOk()->assertJsonPath('data.id', $id);
        $this->assertSame([3000, 2000], [$this->available(), $this->reserved()]);
        $this->assertNotNull(WalletReservation::acrossTenants()->sole()->visitor_device_id);

        // Reserved credit cannot be spent online.
        $this->asUser($this->member($this->org), 'POST', $this->eventUrl('purchases'), ['wallet' => $this->wallet->uuid, 'lines' => [$this->sale(3500)]], self::key())
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_funds');

        // Limit on the total offline budget (config: 5000).
        $this->asVisitor($this->visitorToken, 'POST', $url, ['amount' => 3500], self::key())->assertUnprocessable();

        $this->asVisitor($this->visitorToken, 'POST', $url.'/'.$id.'/release')->assertOk()->assertJsonPath('data.status', 'released');
        $this->asVisitor($this->visitorToken, 'POST', $url.'/'.$id.'/release')->assertOk();
        $this->assertSame([5000, 0], [$this->available(), $this->reserved()]);
        $this->assertSame(1, $this->entries('offline_release'));

        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/wallets/'.$this->wallet->uuid)->assertJsonPath('data.balance.reserved_offline', 0);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_reservations_need_credit_and_expire(): void
    {
        $url = self::API.'/visitor/wallets/'.$this->wallet->uuid.'/reservations';
        $this->asVisitor($this->visitorToken, 'POST', $url, ['amount' => 1000], self::key())->assertStatus(409)->assertJsonPath('code', 'insufficient_funds');

        $this->topUpOnline(1500);
        $this->asVisitor($this->visitorToken, 'POST', $url, ['amount' => 1000], self::key())->assertCreated();
        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/wallets/'.$this->wallet->uuid)->assertJsonPath('data.balance.reserved_offline', 1000);

        $this->travel(25)->hours();
        Artisan::call('eventos:finance:maintain');

        $this->assertSame('expired', WalletReservation::acrossTenants()->sole()->status);
        $this->assertSame([1500, 0], [$this->available(), $this->reserved()]);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }
}
