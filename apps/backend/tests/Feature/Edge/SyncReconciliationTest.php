<?php

namespace Tests\Feature\Edge;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Models\SyncAnomaly;
use EventOS\Modules\Edge\Models\SyncBatch;
use EventOS\Modules\Edge\Support\Es256;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Payments\Finance\Reconciler;
use EventOS\Modules\Payments\Models\FinancialDiscrepancy;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Wallet\Models\WalletReservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithEdge;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/**
 * Sprint 8: central synchronization and financial reconciliation.
 *
 * Partial sync, repeated sync, wrong signature, duplicate transaction, missing allocation,
 * (cloud and local) server restart, and the reconciliation itself — including the rule that a
 * financial difference is never corrected automatically, only through an audited decision.
 */
class SyncReconciliationTest extends TestCase
{
    use InteractsWithEdge, InteractsWithPayments;

    private string $allocation;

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
        $this->allocation = $this->allocate()[0]['allocation']; // 15000 reserved offline
    }

    public function test_partial_sync_registers_the_gap_and_a_late_record_fills_it(): void
    {
        $beer = $this->product(300);
        [$r1, $r2, $r3] = [$this->sale($beer), $this->sale($beer), $this->sale($beer)];

        // The local server was offline: it reports three unsynced records.
        $this->edge('POST', 'heartbeat', ['unsynced' => 3, 'last_server_seq' => 3, 'mode' => 'offline'])->assertOk();
        $this->assertSame('behind', $this->syncStatus()['servers'][0]['state']);
        $this->assertSame(3, $this->syncStatus()['servers'][0]['behind_by']);

        // Only records 1 and 3 arrive (the batch with record 2 was lost on the way).
        $results = $this->sync([$r1, $r3])->assertOk()->json('data.results');
        $this->assertSame(['accepted', 'accepted'], array_column($results, 'status'));
        $this->assertSame(['server_chain_gap', 'device_sequence_gap'], $results[1]['flags']);
        $status = $this->syncStatus()['servers'][0];
        $this->assertSame('gaps', $status['state']);
        $this->assertSame([['from' => 2, 'to' => 2, 'quarantined' => []]], $status['gaps']);
        $this->assertSame(1, $status['open_reviews']);
        $this->assertSame(600, $this->consumed());

        // The reconciliation registers the missing record as a difference.
        $run = $this->reconcile();
        $this->assertSame('discrepancies', $run->status);
        $this->assertSame([['check' => 'offline_sync', 'reference' => $this->server['uuid'].':seq:2-2']], array_map(fn ($d) => array_intersect_key($d, array_flip(['check', 'reference'])), $run->discrepancies));
        $this->assertSame(1, $run->totals['offline_missing_records']);

        // Record 2 arrives late: processed normally, linked on both sides, head unchanged.
        $late = $this->sync([$r2])->assertOk()->json('data.results.0');
        $this->assertSame('accepted', $late['status']);
        $this->assertTrue($late['late']);
        $this->assertArrayNotHasKey('flags', $late);
        $this->assertSame(3, DB::table('local_servers')->where('uuid', $this->server['uuid'])->value('last_server_seq'));
        $this->assertSame(900, $this->consumed());

        $status = $this->syncStatus()['servers'][0];
        $this->assertSame('in_sync', $status['state']);
        $this->assertSame([], $status['gaps']);
        $this->assertSame(['count' => 3, 'late' => 1], $status['transactions']);
        $review = SyncAnomaly::acrossTenants()->where('kind', 'review')->sole();
        $this->assertSame(['resolved', 'gap_filled'], [$review->status, $review->resolution]);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'edge.anomaly.gap_filled')->exists());

        // The ledger agrees again; the registered difference is no longer detected but stays
        // open until a person closes it.
        $this->assertSame('balanced', $this->reconcile()->status);
        $difference = FinancialDiscrepancy::acrossTenants()->sole();
        $this->assertSame('open', $difference->status);
        $this->assertNotNull($difference->cleared_at);
    }

    public function test_repeated_sync_books_every_record_exactly_once(): void
    {
        $beer = $this->product(400);
        $records = [$this->sale($beer), $this->sale($beer)];
        $batch = (string) Str::uuid7();

        $first = $this->sync($records, $batch)->assertOk()->json('data.results');
        $again = $this->sync($records, $batch)->assertOk()->json('data.results');
        $this->assertSame($first, $again, 'the same batch gets its stored results back');

        // The local server resends the same records in a new batch.
        $resent = $this->sync($records)->assertOk()->json('data.results');
        $this->assertSame(['duplicate', 'duplicate'], array_column($resent, 'status'));
        $this->assertSame(['accepted', 'accepted'], array_column($resent, 'result'));

        // The same batch uuid with other content is refused.
        $this->sync([$records[0]], $batch)->assertUnprocessable()->assertJsonPath('code', 'batch_reused');

        $this->assertSame(2, OfflineTransaction::acrossTenants()->count());
        $this->assertSame(2, Sale::acrossTenants()->where('channel', 'offline')->count());
        $this->assertSame(800, $this->consumed());
        $this->assertSame(15000 - 800, $this->reserved());
        $this->assertSame(0, SyncAnomaly::acrossTenants()->count(), 'a retry is not an anomaly');
        $this->assertSame(2, $this->syncStatus()['servers'][0]['batches']['count']);
        $this->assertSame('balanced', $this->reconcile()->status);
    }

    public function test_a_wrong_signature_is_quarantined_never_booked_and_only_closed_by_a_person(): void
    {
        $beer = $this->product(500);
        $forgedDevice = $this->sale($beer);
        $forgedDevice['device_signature'] = Es256::sign($forgedDevice['device_payload'], self::p256());
        $forgedServer = $this->sale($beer);
        $forgedServer['server_signature'] = Es256::sign($forgedServer['server_payload'], self::p256());

        $results = $this->sync([$forgedDevice, $forgedServer])->assertOk()->json('data.results');
        $this->assertSame(['rejected', 'rejected'], array_column($results, 'status'));
        $this->assertSame(['invalid_device_signature', 'invalid_server_signature'], array_column($results, 'code'));
        $this->assertNotEmpty($results[0]['quarantine']);
        $this->assertSame(0, OfflineTransaction::acrossTenants()->count());
        $this->assertSame(0, $this->consumed());
        $this->assertSame(15000, $this->reserved());

        // Resent: still one entry each, occurrences counted.
        $this->sync([$forgedDevice])->assertOk()->assertJsonPath('data.results.0.quarantine', $results[0]['quarantine']);
        $admin = $this->member($this->org);
        $list = $this->asUser($admin, 'GET', $this->eventUrl('edge/anomalies?kind=quarantine&status=open'))->assertOk()->json('data');
        $this->assertCount(2, $list);
        $entry = collect($list)->firstWhere('id', $results[0]['quarantine']);
        $this->assertSame(['invalid_device_signature', 500, 2, $this->allocation], [$entry['code'], $entry['amount'], $entry['occurrences'], $entry['allocation']]);
        // The record is kept verbatim as evidence.
        $this->asUser($admin, 'GET', $this->eventUrl('edge/anomalies/'.$entry['id']))->assertOk()->assertJsonPath('data.record.device_signature', $forgedDevice['device_signature']);

        // The local server cannot settle the allocation while its records are in quarantine.
        $this->edge('POST', 'allocations/'.$this->allocation.'/release', ['consumed_amount' => 1000, 'transaction_count' => 2])
            ->assertStatus(409)->assertJsonPath('code', 'unsynced_transactions')->assertJsonPath('quarantined_count', 2)->assertJsonPath('quarantined_amount', 1000);

        // Reprocessing does not make a forged signature valid; the entry stays open.
        $this->asUser($admin, 'POST', $this->eventUrl('edge/anomalies/'.$entry['id'].'/resolve'), ['action' => 'reprocess', 'note' => 'Opnieuw proberen'])
            ->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.reprocess_result.code', 'invalid_device_signature');

        // Closing needs a note and finance rights; it is audited and books nothing.
        $this->asUser($admin, 'POST', $this->eventUrl('edge/anomalies/'.$entry['id'].'/resolve'), ['action' => 'dismiss'])->assertUnprocessable();
        $this->asUser($admin, 'POST', $this->eventUrl('edge/anomalies/'.$entry['id'].'/resolve'), ['action' => 'acknowledge', 'note' => 'Niet van toepassing'])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_resolution');
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->asUser($staff, 'POST', $this->eventUrl('edge/anomalies/'.$entry['id'].'/resolve'), ['action' => 'dismiss', 'note' => 'Vervalst record'])->assertForbidden();
        $this->asUser($admin, 'POST', $this->eventUrl('edge/anomalies/'.$entry['id'].'/resolve'), ['action' => 'dismiss', 'note' => 'Vervalste handtekening, niet aanrekenen'])
            ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.resolution', 'dismissed');
        $this->asUser($admin, 'POST', $this->eventUrl('edge/anomalies/'.$entry['id'].'/resolve'), ['action' => 'dismiss', 'note' => 'Nog eens'])
            ->assertStatus(409)->assertJsonPath('code', 'anomaly_already_resolved');
        $audit = DB::table('audit_logs')->where('action', 'edge.anomaly.dismissed')->sole();
        $this->assertSame($admin->id, $audit->actor_user_id);
        $this->assertSame('Vervalste handtekening, niet aanrekenen', json_decode($audit->metadata, true)['note']);
        $this->assertSame(0, $this->consumed());
        $this->assertSame(15000, $this->reserved());
    }

    public function test_a_duplicate_transaction_is_booked_once_and_a_reused_tx_is_quarantined(): void
    {
        $beer = $this->product(250);
        $record = $this->sale($beer);

        $results = $this->sync([$record, $record])->assertOk()->json('data.results');
        $this->assertSame(['accepted', 'duplicate'], array_column($results, 'status'));
        $this->assertSame($results[0]['server_seq'], $results[1]['server_seq']);

        // Another payment under the same tx uuid: evidence of a fault, quarantined.
        $tx = json_decode($record['device_payload'], true)['tx'];
        $reuse = $this->sale($this->product(900), ['tx' => $tx], ['tx' => $tx]);
        $this->sync([$reuse])->assertOk()->assertJsonPath('data.results.0.status', 'rejected')->assertJsonPath('data.results.0.code', 'tx_reused');

        $this->assertSame(1, OfflineTransaction::acrossTenants()->count());
        $this->assertSame(250, $this->consumed());
        $anomaly = SyncAnomaly::acrossTenants()->sole();
        $this->assertSame(['quarantine', 'tx_reused', $tx, 900], [$anomaly->kind, $anomaly->code, $anomaly->tx, $anomaly->amount]);
        $this->assertContains('quarantine:'.$anomaly->uuid, array_column($this->reconcile()->discrepancies, 'reference'));
    }

    public function test_a_payment_against_a_missing_allocation_is_quarantined_and_resolved_through_an_audited_decision(): void
    {
        $beer = $this->product(700);
        $unknown = (string) Str::uuid7();
        $result = $this->sync([$this->sale($beer, [], ['allocation' => $unknown])])->assertOk()->json('data.results.0');
        $this->assertSame(['rejected', 'allocation_unknown'], [$result['status'], $result['code']]);
        $this->assertSame(0, Sale::acrossTenants()->count());
        $this->assertSame(20000 - 15000, $this->available());

        $anomaly = SyncAnomaly::acrossTenants()->where('uuid', $result['quarantine'])->sole();
        $this->assertSame([$unknown, 700], [$anomaly->allocation_uuid, $anomaly->amount]);
        $status = $this->syncStatus();
        $this->assertSame('attention', $status['servers'][0]['state']);
        $this->assertSame(['count' => 1, 'amount' => 700], $status['servers'][0]['open_quarantine']);

        // The reconciliation shows what the local server took and the cloud did not book.
        $run = $this->reconcile();
        $this->assertSame([['check' => 'offline_sync', 'reference' => 'quarantine:'.$anomaly->uuid, 'expected' => 700, 'actual' => 0]],
            array_map(fn ($d) => array_intersect_key($d, array_flip(['check', 'reference', 'expected', 'actual'])), $run->discrepancies));
        $admin = $this->member($this->org);
        $difference = $this->asUser($admin, 'GET', $this->orgUrl($this->org, 'finance/discrepancies?status=open'))->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(-700, $difference['difference']);

        // A second run finds the same difference: counted, not duplicated, not corrected.
        $this->reconcile();
        $this->assertSame(2, FinancialDiscrepancy::acrossTenants()->sole()->occurrences);
        $this->assertSame(20000 - 15000, $this->available());

        // The organizer decides: not charged. Then the difference is closed with a reference.
        $this->asUser($admin, 'POST', $this->eventUrl('edge/anomalies/'.$anomaly->uuid.'/resolve'), ['action' => 'dismiss', 'note' => 'Allocatie bestaat niet; verlies organisator'])->assertOk();
        $this->asUser($admin, 'POST', $this->orgUrl($this->org, 'finance/discrepancies/'.$difference['id'].'/resolve'), ['resolution' => 'corrected', 'note' => 'Quarantaine afgewezen na controle'])
            ->assertUnprocessable();
        $this->asUser($admin, 'POST', $this->orgUrl($this->org, 'finance/discrepancies/'.$difference['id'].'/resolve'), ['resolution' => 'explained', 'note' => 'kort'])
            ->assertUnprocessable();
        $this->asUser($admin, 'POST', $this->orgUrl($this->org, 'finance/discrepancies/'.$difference['id'].'/resolve'), [
            'resolution' => 'corrected', 'note' => 'Quarantaine afgewezen na controle', 'correction_reference' => 'anomaly:'.$anomaly->uuid,
        ])->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.correction_reference', 'anomaly:'.$anomaly->uuid);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'financial_discrepancy.corrected')->where('actor_user_id', $admin->id)->exists());

        $this->assertSame('balanced', $this->reconcile()->status);
        $this->assertSame(0, FinancialDiscrepancy::acrossTenants()->where('status', 'open')->count());
    }

    public function test_a_cloud_restart_mid_batch_and_a_local_server_restart_never_double_book(): void
    {
        $beer = $this->product(350);
        $records = [$this->sale($beer), $this->sale($beer), $this->sale($beer), $this->sale($beer)];
        $batch = (string) Str::uuid7();

        // The cloud process dies while storing the third record.
        $crash = true;
        $stored = 0;
        OfflineTransaction::creating(function () use (&$crash, &$stored): void {
            if ($crash && ++$stored === 3) {
                throw new \RuntimeException('simulated process crash');
            }
        });
        $this->sync($records, $batch)->assertStatus(500);
        $crash = false;
        $this->assertSame(2, OfflineTransaction::acrossTenants()->count(), 'the first two records were committed');
        $this->assertFalse(SyncBatch::acrossTenants()->where('uuid', $batch)->exists(), 'the batch never completed');
        $this->assertSame(700, $this->consumed());

        // The local server got no answer and sends the same batch again.
        $results = $this->sync($records, $batch)->assertOk()->json('data.results');
        $this->assertSame(['duplicate', 'duplicate', 'accepted', 'accepted'], array_column($results, 'status'));
        $this->assertSame([1, 2, 3, 4], array_column($results, 'server_seq'));

        // The local server restarts and resends everything under a new batch uuid.
        $this->assertSame(['duplicate', 'duplicate', 'duplicate', 'duplicate'], array_column($this->sync($records)->assertOk()->json('data.results'), 'status'));

        $this->assertSame(4, Sale::acrossTenants()->where('channel', 'offline')->count());
        $this->assertSame(1400, $this->consumed());
        $this->assertSame(15000 - 1400, $this->reserved());
        $this->assertSame(4, (int) WalletReservation::acrossTenants()->where('uuid', $this->allocation)->value('transaction_count'));
        $this->assertSame('in_sync', $this->syncStatus()['servers'][0]['state']);

        // It settles the allocation on figures the cloud now fully knows.
        $this->edge('POST', 'allocations/'.$this->allocation.'/release', ['consumed_amount' => 1400, 'transaction_count' => 4])
            ->assertOk()->assertJsonPath('data.status', 'settled')->assertJsonPath('data.released_amount', 15000 - 1400);
        $this->assertSame(20000 - 1400, $this->available());
        $this->assertSame('balanced', $this->reconcile()->status);
    }

    public function test_financial_reconciliation_reports_revenue_and_never_corrects_a_difference_automatically(): void
    {
        $admin = $this->member($this->org);
        $beer = $this->product(400, '21', 100, 'Pils');
        $food = $this->inOrg($this->liveEvent, function (): Terminal {
            $pos = PointOfSale::query()->create(['event_id' => $this->liveEvent->id, 'name' => 'Foodstand', 'type' => 'food']);

            return Terminal::query()->create(['event_id' => $this->liveEvent->id, 'point_of_sale_id' => $pos->id, 'name' => 'Food 1']);
        });
        $fries = $this->product(450, '6', 0, 'Frietjes', null, $food);

        // Offline at the bar (Terminal 1): 2 × 500; online at the bar: 500; online at food: 2 × 450,
        // of which one portion is refunded.
        $this->sync([$this->sale($beer), $this->sale($beer)])->assertOk();
        $this->asUser($admin, 'POST', $this->salesUrl(), ['wallet' => $this->wallet->uuid, 'items' => [['product' => $beer->uuid, 'quantity' => 1]]], self::key())->assertCreated();
        $foodSale = $this->asUser($admin, 'POST', $this->salesUrl($food), ['wallet' => $this->wallet->uuid, 'items' => [['product' => $fries->uuid, 'quantity' => 2]]], self::key())->assertCreated()->json('data.id');
        $this->asUser($admin, 'POST', $this->eventUrl('sales/'.$foodSale.'/refunds'), ['items' => [['line' => 1, 'quantity' => 1]]], self::key())->assertCreated();
        $this->asUser($admin, 'POST', $this->eventUrl('wallets/'.$this->wallet->uuid.'/topups'), ['amount' => 1000, 'channel' => 'pos_cash'], self::key())->assertCreated();

        $report = $this->asUser($admin, 'GET', $this->eventUrl('finance/revenue'))->assertOk()->json('data');
        $this->assertSame(['count' => 4, 'gross' => 2400, 'refunded' => 450, 'net' => 1950], array_intersect_key($report['revenue'], array_flip(['count', 'gross', 'refunded', 'net'])));
        $this->assertSame(1000, $report['revenue']['offline_net']);
        $this->assertSame(950, $report['revenue']['online_net']);
        $this->assertSame(['count' => 2, 'gross' => 1000, 'refunded' => 0, 'net' => 1000], $report['sales_by_channel']['offline']);
        $this->assertSame(['count' => 2, 'gross' => 1400, 'refunded' => 450, 'net' => 950], $report['sales_by_channel']['online']);
        $this->assertSame(['Bar' => 1500, 'Foodstand' => 450], array_column($report['by_point_of_sale'], 'net', 'name'));
        $this->assertSame(['Terminal 1' => 1500, 'Food 1' => 450], array_column($report['by_terminal'], 'net', 'name'));
        $this->assertSame(['Terminal 1' => 1000, 'Food 1' => 0], array_column($report['by_terminal'], 'offline_net', 'name'));
        $this->assertSame(21000, $report['topups']['total']);
        $this->assertSame(['online' => 20000, 'pos_cash' => 1000], array_map(fn ($c) => $c['amount'], $report['topups']['by_channel']));
        $this->assertSame(450, $report['refunds']['succeeded_total']);
        $this->assertSame(1, $report['offline_allocations']['open_count']);
        $this->assertSame(['amount' => 15000, 'consumed' => 1000, 'remaining' => 14000], array_intersect_key($report['offline_allocations']['open'][0], array_flip(['amount', 'consumed', 'remaining'])));
        $this->assertSame(14000, $report['offline_allocations']['reserved_offline_ledger'], 'the open allocations equal the ledger account 2110');
        $this->assertSame(0, $report['reconciliation']['open_differences']);

        $org = $this->asUser($admin, 'GET', $this->orgUrl($this->org, 'finance/revenue'))->assertOk()->json('data.events.0');
        $this->assertSame([1950, 1000, 950, 21000, 450], [$org['sales']['net'], $org['sales']['offline_net'], $org['sales']['online_net'], $org['topups'], $org['refunds']]);
        $this->assertSame(['count' => 1, 'remaining' => 14000], $org['open_offline_allocations']);

        $this->assertSame('balanced', $this->reconcile()->status);

        // Someone changes an allocation directly in the database.
        DB::table('wallet_reservations')->where('uuid', $this->allocation)->increment('consumed_amount', 100);
        $run = $this->reconcile();
        $this->assertSame([['check' => 'offline_allocations', 'reference' => $this->allocation, 'expected' => 1000, 'actual' => 1100]],
            array_map(fn ($d) => array_intersect_key($d, array_flip(['check', 'reference', 'expected', 'actual'])), $run->discrepancies));
        $this->reconcile();

        // Registered once, seen twice, and nothing was corrected: the tampered value is still there.
        $difference = FinancialDiscrepancy::acrossTenants()->sole();
        $this->assertSame([2, 'open', 100, $this->liveEvent->id], [$difference->occurrences, $difference->status, $difference->difference, $difference->event_id]);
        $this->assertSame(1100, $this->consumed());
        $this->assertSame(14000, $report['offline_allocations']['reserved_offline_ledger']);
        $this->assertSame(1, $this->asUser($admin, 'GET', $this->eventUrl('finance/revenue'))->json('data.reconciliation.open_differences'));
        $this->assertTrue(DB::table('audit_logs')->where('action', 'financial_discrepancy.registered')->exists());

        // Only a person with finance rights closes it, with a note; that changes no figure.
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->asUser($staff, 'POST', $this->orgUrl($this->org, 'finance/discrepancies/'.$difference->uuid.'/resolve'), ['resolution' => 'explained', 'note' => 'Onderzocht en verklaard'])->assertForbidden();
        $this->asUser($admin, 'POST', $this->orgUrl($this->org, 'finance/discrepancies/'.$difference->uuid.'/resolve'), ['resolution' => 'explained', 'note' => 'Handmatige wijziging onderzocht; incident INC-42'])
            ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.still_detected', true);
        $this->assertSame(1100, $this->consumed());
        $audit = DB::table('audit_logs')->where('action', 'financial_discrepancy.explained')->sole();
        $this->assertSame($admin->id, $audit->actor_user_id);

        // The same difference again stays resolved; if the numbers change it is a new one.
        $this->reconcile();
        $this->assertSame(0, FinancialDiscrepancy::acrossTenants()->where('status', 'open')->count());
        DB::table('wallet_reservations')->where('uuid', $this->allocation)->increment('consumed_amount', 1);
        $this->reconcile();
        $this->assertSame(1, FinancialDiscrepancy::acrossTenants()->where('status', 'open')->count());
    }

    public function test_sync_status_anomalies_and_reports_stay_within_the_organization(): void
    {
        $result = $this->sync([$this->sale($this->product(300), [], ['allocation' => (string) Str::uuid7()])])->assertOk()->json('data.results.0');
        $this->reconcile();
        $difference = FinancialDiscrepancy::acrossTenants()->sole();

        $orgB = $this->organization();
        $eventB = $this->event($orgB, ['currency' => 'EUR'], EventStatus::Live);
        $adminB = $this->member($orgB);

        // B's admin on A's URLs: refused.
        foreach (['edge/sync-status', 'edge/anomalies', 'edge/anomalies/'.$result['quarantine'], 'finance/revenue'] as $path) {
            $this->assertContains($this->asUser($adminB, 'GET', $this->eventUrl($path))->status(), [403, 404], $path);
        }
        $this->assertContains($this->asUser($adminB, 'POST', $this->eventUrl('edge/anomalies/'.$result['quarantine'].'/resolve'), ['action' => 'dismiss', 'note' => 'Niet van ons'])->status(), [403, 404]);
        $this->assertContains($this->asUser($adminB, 'GET', $this->orgUrl($this->org, 'finance/discrepancies'))->status(), [403, 404]);
        $this->assertContains($this->asUser($adminB, 'POST', $this->orgUrl($this->org, 'finance/discrepancies/'.$difference->uuid.'/resolve'), ['resolution' => 'explained', 'note' => 'Poging over de grens'])->status(), [403, 404]);

        // B's own URLs never show A's data, even with A's identifiers.
        $this->asUser($adminB, 'GET', $this->eventUrl('edge/anomalies', $eventB))->assertOk()->assertJsonCount(0, 'data');
        $this->asUser($adminB, 'GET', $this->eventUrl('edge/anomalies/'.$result['quarantine'], $eventB))->assertNotFound();
        $this->asUser($adminB, 'POST', $this->eventUrl('edge/anomalies/'.$result['quarantine'].'/resolve', $eventB), ['action' => 'dismiss', 'note' => 'Niet van ons'])->assertNotFound();
        $this->asUser($adminB, 'GET', $this->orgUrl($orgB, 'finance/discrepancies'))->assertOk()->assertJsonCount(0, 'data');
        $this->asUser($adminB, 'POST', $this->orgUrl($orgB, 'finance/discrepancies/'.$difference->uuid.'/resolve'), ['resolution' => 'explained', 'note' => 'Poging over de grens'])->assertNotFound();
        $this->assertSame([], $this->asUser($adminB, 'GET', $this->eventUrl('edge/sync-status', $eventB))->assertOk()->json('data.servers'));
        $this->assertSame(0, $this->asUser($adminB, 'GET', $this->eventUrl('finance/revenue', $eventB))->assertOk()->json('data.revenue.count'));
        $this->assertSame([$eventB->uuid], array_column(array_column($this->asUser($adminB, 'GET', $this->orgUrl($orgB, 'finance/revenue'))->assertOk()->json('data.events'), 'event'), 'id'));

        // B's reconciliation does not see A's quarantine.
        $runB = $this->tenant()->runAs($orgB, fn () => app(Reconciler::class)->run());
        $this->assertSame('balanced', $runB->status);
        $this->assertSame('open', SyncAnomaly::acrossTenants()->where('uuid', $result['quarantine'])->value('status'));
    }

    // ---------------------------------------------------------------------------------------

    /** A one-line offline sale signed by the device and the local server. */
    private function sale(Product $product, array $device = [], array $server = []): array
    {
        return $this->record($this->allocation, [['product' => $product, 'qty' => 1]], $device, $server);
    }

    private function consumed(): int
    {
        return (int) WalletReservation::acrossTenants()->where('uuid', $this->allocation)->value('consumed_amount');
    }

    /** @return array<string, mixed> */
    private function syncStatus(): array
    {
        return $this->asUser($this->member($this->org), 'GET', $this->eventUrl('edge/sync-status'))->assertOk()->json('data');
    }
}
