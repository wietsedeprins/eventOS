<?php

namespace Tests\Feature\Edge;

use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Support\Es256;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Modules\Wallet\Qr\QrCode;
use EventOS\Modules\Wallet\SnapshotSigner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithEdge;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

class OfflinePaymentSyncTest extends TestCase
{
    use InteractsWithEdge, InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
        $this->topUpOnline(20000);
        $this->createQr();
        $this->enrollServer();
        $this->enrollDevice();
        $cashier = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $cashier, SystemRoles::EVENT_STAFF);
        $this->assignToTerminal($cashier, $this->terminal(), true);
        $this->cashier = $cashier->uuid;
    }

    public function test_allocations_reserve_the_budget_up_front_and_are_idempotent(): void
    {
        $grants = $this->edge('POST', 'allocations', ['idempotency_key' => 'alloc-first-1'])->assertOk()->json('data.allocations');
        $this->assertCount(1, $grants);
        $this->assertTrue(app(SnapshotSigner::class)->verify($grants[0]['data'], $grants[0]['signature']), 'grants are signed by the platform key');
        $grant = json_decode($grants[0]['data'], true);
        $this->assertSame(15000, $grant['amount'], 'capped at the policy per wallet');
        $this->assertSame($this->wallet->uuid, $grant['wallet']);
        $this->assertSame([['uuid' => $this->qr['uuid'], 'secret' => $this->qr['secret']]], $grant['media']);

        $this->assertSame(5000, $this->available());
        $this->assertSame(15000, $this->reserved());

        // Retry with the same key: the same allocation; a new key: nothing more (cap reached).
        $this->assertSame($grant['allocation'], json_decode($this->edge('POST', 'allocations', ['idempotency_key' => 'alloc-first-1'])->json('data.allocations.0.data'), true)['allocation']);
        $this->assertSame([], $this->allocate());
        $this->assertSame(15000, $this->reserved());

        // Spending is reported, the allocation is topped up again to the cap.
        $beer = $this->product(400);
        $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 5]])])->assertOk()->assertJsonPath('data.results.0.status', 'accepted');
        $top = $this->allocate();
        $this->assertSame(2000, $top[0]['amount']);
        $this->assertSame('balanced', $this->reconcile()->status);
    }

    public function test_a_synced_offline_payment_is_booked_once_from_the_allocation(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(350, '21', 100, 'Pils');
        // A price planned for the event's opening (valid_from in the future, as the demo data has)
        // applies from the moment it was set, just like an online sale.
        ProductPrice::acrossTenants()->where('product_id', $beer->id)->update(['valid_from' => now()->addMonths(6)]);
        $record = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 2]]);
        $batch = (string) Str::uuid7();

        $result = $this->sync([$record], $batch)->assertOk()->json('data.results.0');
        $this->assertSame('accepted', $result['status']);
        $sale = Sale::acrossTenants()->where('uuid', $result['sale'])->firstOrFail();
        $this->assertSame(900, $sale->amount);
        $this->assertSame('offline', $sale->channel);
        $this->assertSame(100 * 2, $sale->deposit_amount);

        $reservation = WalletReservation::acrossTenants()->where('uuid', $grant['allocation'])->firstOrFail();
        $this->assertSame(900, $reservation->consumed_amount);
        $this->assertSame(1, $reservation->transaction_count);
        $this->assertSame(15000 - 900, $this->reserved());
        $this->assertSame(5000, $this->available(), 'available credit untouched');

        // The same batch again, and the same record in another batch: never booked twice.
        $this->assertSame([$result], $this->sync([$record], $batch)->assertOk()->json('data.results'));
        $this->sync([$record])->assertOk()->assertJsonPath('data.results.0.status', 'duplicate')->assertJsonPath('data.results.0.result', 'accepted');
        $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]])], $batch)->assertUnprocessable()->assertJsonPath('code', 'batch_reused');
        $this->assertSame(1, Sale::acrossTenants()->where('channel', 'offline')->count());

        $balances = $this->balances();
        $this->assertSame(15000 - 900, $balances[AccountCode::OfflineReserved->value]);
        $this->assertSame('balanced', $this->reconcile()->status);
    }

    public function test_a_reused_tx_uuid_with_other_content_is_rejected(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(300);
        $first = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]]);
        $this->sync([$first])->assertOk();
        $tx = json_decode($first['device_payload'], true)['tx'];

        $replay = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 3]], ['tx' => $tx]);
        $this->sync([$replay])->assertOk()->assertJsonPath('data.results.0.status', 'rejected')->assertJsonPath('data.results.0.code', 'tx_reused');
        $this->assertSame(300, WalletReservation::acrossTenants()->where('uuid', $grant['allocation'])->value('consumed_amount'));
    }

    public function test_records_with_invalid_signatures_or_bindings_are_never_booked(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(500);

        $tampered = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]]);
        $tampered['device_payload'] = str_replace('"qty":1', '"qty":9', $tampered['device_payload']);
        $this->sync([$tampered])->assertOk()->assertJsonPath('data.results.0.code', 'binding_mismatch'); // request hash no longer matches

        $badServer = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]]);
        $badServer['server_signature'] = Es256::sign($badServer['server_payload'], self::p256());
        $this->sync([$badServer])->assertOk()->assertJsonPath('data.results.0.status', 'rejected')->assertJsonPath('data.results.0.code', 'invalid_server_signature');

        $badDevice = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]]);
        $badDevice['device_signature'] = Es256::sign($badDevice['device_payload'], self::p256());
        $this->sync([$badDevice])->assertOk()->assertJsonPath('data.results.0.code', 'invalid_device_signature');

        $otherWallet = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], [], ['wallet' => (string) Str::uuid7()]);
        $this->sync([$otherWallet])->assertOk()->assertJsonPath('data.results.0.code', 'allocation_mismatch');

        $this->sync([['device_payload' => '{}', 'device_signature' => 'x', 'server_payload' => '{}', 'server_signature' => 'x']])
            ->assertOk()->assertJsonPath('data.results.0.code', 'malformed');

        $this->assertSame(0, OfflineTransaction::acrossTenants()->count());
        $this->assertSame(0, Sale::acrossTenants()->count());
    }

    public function test_business_rule_violations_become_conflicts_for_the_organizer(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(400);

        $badQr = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], [], [], null, QrCode::generate($this->qr['uuid'], QrCode::newSecret(), QrCode::step(time())));
        $this->sync([$badQr])->assertOk()->assertJsonPath('data.results.0.status', 'conflict')->assertJsonPath('data.results.0.code', 'invalid_qr');

        $wrongPrice = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]]);
        $device = json_decode($wrongPrice['device_payload'], true);
        $wrongPrice = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], ['lines' => [array_merge($device['lines'][0], ['unit' => 1])], 'amount' => 1]);
        $this->sync([$wrongPrice])->assertOk()->assertJsonPath('data.results.0.code', 'price_mismatch');

        $expensive = $this->product(9000);
        $this->sync([$this->record($grant['allocation'], [['product' => $expensive, 'qty' => 1]])])->assertOk()->assertJsonPath('data.results.0.status', 'accepted');
        $this->sync([$this->record($grant['allocation'], [['product' => $expensive, 'qty' => 1]])])->assertOk()
            ->assertJsonPath('data.results.0.status', 'conflict')->assertJsonPath('data.results.0.code', 'allocation_exceeded');

        $this->assertSame(9000, WalletReservation::acrossTenants()->where('uuid', $grant['allocation'])->value('consumed_amount'));
        $this->asUser($this->member($this->org), 'GET', $this->eventUrl('edge/transactions?status=conflict'))->assertOk()->assertJsonCount(3, 'data');
        // The ledger agrees; what the local server authorized but the cloud did not book is a
        // registered difference until the organizer decides (Sprint 8).
        $run = $this->reconcile();
        $this->assertSame(['offline_sync'], array_values(array_unique(array_column($run->discrepancies, 'check'))));
        $this->assertSame(3, $run->totals['offline_conflicts']);
    }

    public function test_settlement_requires_every_payment_and_returns_only_the_unused_part(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(1000);
        $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 2]])])->assertOk();
        $unsynced = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]]);
        $release = fn (int $consumed, int $count) => $this->edge('POST', 'allocations/'.$grant['allocation'].'/release', ['consumed_amount' => $consumed, 'transaction_count' => $count]);

        // The server says it spent 3000 in 2 payments, the cloud knows 2000 in 1 → refuse.
        $release(3000, 2)->assertStatus(409)->assertJsonPath('code', 'unsynced_transactions')->assertJsonPath('cloud_consumed', 2000);
        $this->sync([$unsynced])->assertOk();
        $release(3000, 2)->assertOk()->assertJsonPath('data.status', 'settled')->assertJsonPath('data.released_amount', 12000);
        $release(3000, 2)->assertOk()->assertJsonPath('data.status', 'settled'); // idempotent

        $this->assertSame(0, $this->reserved());
        $this->assertSame(20000 - 3000, $this->available());
        $this->assertSame('balanced', $this->reconcile()->status);
    }

    public function test_an_open_conflict_blocks_settlement_until_the_organizer_decides(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(400);
        $bad = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], [], [], null, 'EOS1:'.$this->qr['uuid'].':1:AAAAAAAAAAAAAAAAAAAAAA');
        $tx = $this->sync([$bad])->assertOk()->json('data.results.0.tx');
        $release = fn () => $this->edge('POST', 'allocations/'.$grant['allocation'].'/release', ['consumed_amount' => 400, 'transaction_count' => 1]);
        $release()->assertStatus(409)->assertJsonPath('code', 'unresolved_conflicts');

        $admin = $this->member($this->org);
        $this->asUser($admin, 'POST', $this->eventUrl('edge/transactions/'.$tx.'/resolve'), ['action' => 'write_off'])->assertUnprocessable();
        $this->asUser($admin, 'POST', $this->eventUrl('edge/transactions/'.$tx.'/resolve'), ['action' => 'write_off', 'note' => 'QR onleesbaar, klant niet aanrekenen'])
            ->assertOk()->assertJsonPath('data.status', 'written_off');
        $this->asUser($admin, 'POST', $this->eventUrl('edge/transactions/'.$tx.'/resolve'), ['action' => 'accept', 'note' => 'x'])->assertStatus(409)->assertJsonPath('code', 'not_a_conflict');

        $release()->assertOk()->assertJsonPath('data.released_amount', 15000);
        $this->assertSame(20000, $this->available(), 'the visitor is not charged for a written-off payment');
        $this->assertSame('balanced', $this->reconcile()->status);
    }

    public function test_the_organizer_can_accept_a_conflict_which_books_it(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(400);
        $tx = $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], [], [], null, 'EOS1:'.$this->qr['uuid'].':1:AAAAAAAAAAAAAAAAAAAAAA')])->json('data.results.0.tx');

        $this->asUser($this->member($this->org), 'POST', $this->eventUrl('edge/transactions/'.$tx.'/resolve'), ['action' => 'accept', 'note' => 'Bon gecontroleerd'])
            ->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertSame(400, WalletReservation::acrossTenants()->where('uuid', $grant['allocation'])->value('consumed_amount'));
        $this->assertSame('balanced', $this->reconcile()->status);
    }

    public function test_a_device_revoked_after_a_payment_does_not_invalidate_it_but_later_ones_are_conflicts(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(300);
        $before = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], [], [], time() - 60);
        $this->asUser($this->member($this->org), 'POST', $this->eventUrl('edge/devices/'.$this->device['uuid'].'/revoke'))->assertOk();
        $after = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], [], [], time() + 5);

        $results = $this->sync([$before, $after])->assertOk()->json('data.results');
        $this->assertSame(['accepted', 'conflict'], array_column($results, 'status'));
        $this->assertSame('device_revoked', $results[1]['code']);
    }

    public function test_gaps_in_the_signed_chains_are_flagged_for_review(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(300);
        $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]])])->assertOk();
        $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]]); // never delivered: gap in both chains
        $result = $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]])])->assertOk()->json('data.results.0');

        $this->assertSame('accepted', $result['status']);
        $this->assertSame(['server_chain_gap', 'device_sequence_gap'], $result['flags']);
        $this->asUser($this->member($this->org), 'GET', $this->eventUrl('edge/status'))->assertOk()->assertJsonPath('data.flagged_transactions', 1);

        // A used server sequence number again (not a duplicate) is refused and quarantined.
        $this->server['seq'] = 0;
        $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]])])->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')->assertJsonPath('data.results.0.code', 'server_seq_reused');
    }

    public function test_recall_and_blocked_wallets_tell_the_server_to_stop_spending(): void
    {
        $grant = $this->allocate()[0];
        $this->edge('GET', 'allocations')->assertOk()->assertJsonPath('data.0.recall', false);
        $this->asUser($this->member($this->org), 'POST', $this->eventUrl('edge/allocations/'.$grant['allocation'].'/recall'))->assertOk();
        $this->edge('GET', 'allocations')->assertOk()->assertJsonPath('data.0.recall', true);
        $this->assertSame([], $this->allocate(), 'a recalled wallet gets no new allocation');

        $this->edge('POST', 'allocations/'.$grant['allocation'].'/release', ['consumed_amount' => 0, 'transaction_count' => 0])->assertOk()->assertJsonPath('data.status', 'settled');
        $this->assertSame(20000, $this->available());
        $this->assertSame([], $this->allocate(), 'still in the cooldown');
        $this->travel(25)->hours();
        $this->assertCount(1, $this->allocate());
    }

    public function test_the_visitor_cannot_release_an_allocation_held_by_a_local_server(): void
    {
        $grant = $this->allocate()[0];
        $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/reservations/'.$grant['allocation'].'/release')
            ->assertStatus(409)->assertJsonPath('code', 'held_by_local_server');
        $this->assertSame(15000, $this->reserved());
    }

    public function test_maintenance_only_releases_an_unsettled_allocation_after_the_grace_period(): void
    {
        $grant = $this->allocate()[0];
        $beer = $this->product(500);
        $this->sync([$this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]])])->assertOk();

        $this->travel(13)->hours(); // expired (ttl 12h) but within the grace period
        Artisan::call('eventos:finance:maintain');
        $this->assertSame('active', WalletReservation::acrossTenants()->where('uuid', $grant['allocation'])->value('status'));

        $this->travel(73)->hours();
        Artisan::call('eventos:finance:maintain');
        $this->assertSame('expired', WalletReservation::acrossTenants()->where('uuid', $grant['allocation'])->value('status'));
        $this->assertSame(20000 - 500, $this->available());

        // A payment that still arrives now is a conflict, not a booking.
        $late = $this->record($grant['allocation'], [['product' => $beer, 'qty' => 1]], [], [], time() - 85 * 3600);
        $this->sync([$late])->assertOk()->assertJsonPath('data.results.0.code', 'allocation_closed');
        $run = $this->reconcile();
        $this->assertSame([['check' => 'offline_sync', 'expected' => 500, 'actual' => 0]], array_map(fn ($d) => array_intersect_key($d, array_flip(['check', 'expected', 'actual'])), $run->discrepancies));
    }
}
