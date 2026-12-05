<?php

namespace Tests\Feature\Pos;

use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\SaleItem;
use EventOS\Modules\Pos\Models\Terminal;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

class SaleFlowTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
        $this->topUpOnline(5000);
    }

    private function staff(): User
    {
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $staff, SystemRoles::EVENT_STAFF);
        $this->assignToTerminal($staff);

        return $staff;
    }

    private function manager(): User
    {
        $manager = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $manager, SystemRoles::EVENT_EVENT_MANAGER);

        return $manager;
    }

    public function test_cart_checkout_and_receipt(): void
    {
        $staff = $this->staff();
        $pils = $this->line(350, 1, '21', 100, 'Pils');
        $water = $this->line(250, 1, '6', 0, 'Water');
        $cart = ['items' => [$pils, ['product' => $pils['product'], 'quantity' => 2], $water]];

        // Basket: the same product twice is merged into one line; prices come from the server.
        $quote = $this->asUser($staff, 'POST', $this->eventUrl('pos/terminals/'.$this->terminal()->uuid.'/cart'), $cart)->assertOk()->json('data');
        $this->assertSame([3, 1], array_column($quote['lines'], 'quantity'));
        $this->assertSame([1350, 250], array_column($quote['lines'], 'line_total'));
        $this->assertSame(1600, $quote['amount']);
        $this->assertSame(196, $quote['vat_amount']);
        $this->assertSame(300, $quote['deposit_amount']);
        $this->assertSame(5000, $this->available(), 'a quote charges nothing');

        $receipt = $this->asUser($staff, 'POST', $this->salesUrl(), $cart + ['wallet' => $this->wallet->uuid, 'expected_total' => 1600], self::key())
            ->assertCreated()
            ->assertJsonPath('data.number', 1)->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment.method', 'wallet')->assertJsonPath('data.payment.status', 'confirmed')
            ->assertJsonPath('data.amount', 1600)->assertJsonPath('data.net_amount', 1104)
            ->assertJsonPath('data.terminal.id', $this->terminal()->uuid)->assertJsonPath('data.point_of_sale.name', 'Bar')
            ->assertJsonPath('data.event', $this->liveEvent->uuid)->assertJsonPath('data.cashier.id', $staff->uuid)
            ->assertJsonPath('data.items.0.description', 'Pils')->assertJsonPath('data.items.0.line', 1)
            ->assertJsonMissingPath('data.visitor')
            ->json('data');
        $this->assertSame(3400, $this->available());

        // Every sale is linked to event, organization, terminal and its financial transaction.
        $sale = Sale::acrossTenants()->sole();
        $entry = JournalEntry::acrossTenants()->findOrFail($sale->journal_entry_id);
        $this->assertSame([$this->liveEvent->id, $this->org->id, $this->terminal()->id], [$sale->event_id, $sale->organization_id, $sale->terminal_id]);
        $this->assertSame($entry->uuid, $receipt['payment']['transaction']);
        $this->assertSame(['sale', $sale->uuid, $entry->organization_id], [$entry->source_type, $entry->source_uuid, $sale->organization_id]);

        $this->asUser($staff, 'GET', $this->eventUrl('sales/'.$receipt['id']))->assertOk()->assertJsonPath('data.id', $receipt['id']);
        $this->asUser($staff, 'POST', $this->salesUrl(), $cart + ['wallet' => $this->wallet->uuid], self::key())->assertCreated()->assertJsonPath('data.number', 2);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_a_price_change_before_payment_is_refused_and_the_receipt_keeps_its_price(): void
    {
        $staff = $this->staff();
        $admin = $this->member($this->org);
        $line = $this->line(300, 2, name: 'Cola');
        $body = ['wallet' => $this->wallet->uuid, 'items' => [$line]];
        $sale = $this->asUser($staff, 'POST', $this->salesUrl(), $body + ['expected_total' => 600], self::key())->assertCreated()->json('data.id');

        $this->travel(1)->minutes();
        $this->asUser($admin, 'POST', $this->eventUrl('products/'.$line['product'].'/prices'), ['amount' => 350])->assertCreated();

        // The terminal still shows 6,00: the server refuses and charges nothing.
        $this->asUser($staff, 'POST', $this->salesUrl(), $body + ['expected_total' => 600], self::key())
            ->assertStatus(409)->assertJsonPath('code', 'price_changed')->assertJsonPath('expected_total', 600)->assertJsonPath('amount', 700)
            ->assertJsonPath('lines.0.unit_price', 350);
        $this->assertSame(4400, $this->available());

        // After confirming the new total, the sale goes through at the new price.
        $this->asUser($staff, 'POST', $this->salesUrl(), $body + ['expected_total' => 700], self::key())->assertCreated()->assertJsonPath('data.amount', 700);

        // The first receipt is a snapshot: still 3,00 per unit, pointing at the old price period.
        $this->asUser($staff, 'GET', $this->eventUrl('sales/'.$sale))->assertJsonPath('data.items.0.unit_price', 300)->assertJsonPath('data.amount', 600);
        $prices = SaleItem::acrossTenants()->orderBy('id')->pluck('product_price_id')->all();
        $this->assertCount(2, array_unique($prices));
        $this->assertSame(3700, $this->available());
    }

    public function test_duplicate_payment_requests_charge_once(): void
    {
        $staff = $this->staff();
        $admin = $this->member($this->org);
        $line = $this->line(800);
        $key = self::key();
        $body = ['wallet' => $this->wallet->uuid, 'items' => [$line]];

        $id = $this->asUser($staff, 'POST', $this->salesUrl(), $body, $key)->assertCreated()->json('data.id');
        $this->asUser($staff, 'POST', $this->salesUrl(), $body, $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $id);

        // A retry after a price change still returns the original sale, at the original price.
        $this->travel(1)->minutes();
        $this->asUser($admin, 'POST', $this->eventUrl('products/'.$line['product'].'/prices'), ['amount' => 900])->assertCreated();
        $this->asUser($staff, 'POST', $this->salesUrl(), $body, $key)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.amount', 800);

        // The same key for another cart or another wallet is refused.
        $this->asUser($staff, 'POST', $this->salesUrl(), ['wallet' => $this->wallet->uuid, 'items' => [['product' => $line['product'], 'quantity' => 2]]], $key)
            ->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
        $this->asUser($staff, 'POST', $this->salesUrl(), $body)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(4200, $this->available());
        $this->assertSame(1, Sale::acrossTenants()->count());
        $this->assertSame(1, $this->entries('sale'));
    }

    public function test_staff_only_work_their_assigned_terminals(): void
    {
        $admin = $this->member($this->org);
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $staff, SystemRoles::EVENT_STAFF);
        $item = $this->sale(200);
        $sell = fn (?Terminal $t = null) => $this->asUser($staff, 'POST', $this->salesUrl($t), ['wallet' => $this->wallet->uuid, 'items' => [$item]], self::key());

        // Event role alone is not enough: an assignment is required.
        $sell()->assertForbidden();
        $this->asUser($staff, 'GET', $this->eventUrl('pos/terminals'))->assertOk()->assertJsonCount(0, 'data');

        $assignment = $this->asUser($admin, 'POST', $this->eventUrl('terminal-assignments'), ['user' => $staff->uuid, 'terminal' => $this->terminal()->uuid])
            ->assertCreated()->assertJsonPath('data.scope', 'terminal')->json('data.id');
        $this->asUser($staff, 'GET', $this->eventUrl('pos/terminals'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->terminal()->uuid);
        $sell()->assertCreated();

        // A second terminal of the same bar is not covered by a terminal assignment …
        $second = $this->asUser($admin, 'POST', $this->eventUrl('points-of-sale/'.$this->posUuid().'/terminals'), ['name' => 'Terminal 2']);
        $second = Terminal::acrossTenants()->where('uuid', $second->assertCreated()->json('data.id'))->firstOrFail();
        $sell($second)->assertForbidden();
        // … a point-of-sale assignment covers all its terminals.
        $this->asUser($admin, 'POST', $this->eventUrl('terminal-assignments'), ['user' => $staff->uuid, 'point_of_sale' => $this->posUuid()])->assertCreated()->assertJsonPath('data.scope', 'point_of_sale');
        $sell($second)->assertCreated();
        $this->asUser($staff, 'GET', $this->eventUrl('pos/terminals'))->assertJsonCount(2, 'data');

        // Disabled terminal, inactive point of sale, revoked assignment.
        $this->asUser($admin, 'PATCH', $this->eventUrl('terminals/'.$second->uuid), ['status' => 'disabled'])->assertOk();
        $sell($second)->assertStatus(409)->assertJsonPath('code', 'terminal_inactive');
        $this->asUser($admin, 'DELETE', $this->eventUrl('terminal-assignments/'.$assignment))->assertOk()->assertJsonPath('data.active', false);
        $sell()->assertCreated(); // still covered by the point-of-sale assignment
        $this->asUser($admin, 'PATCH', $this->eventUrl('points-of-sale/'.$this->posUuid()), ['is_active' => false])->assertOk();
        $sell()->assertStatus(409)->assertJsonPath('code', 'terminal_inactive');

        // Someone without a selling role at the event cannot be assigned.
        $outsider = $this->member($this->org, SystemRoles::STAFF);
        $this->asUser($admin, 'POST', $this->eventUrl('terminal-assignments'), ['user' => $outsider->uuid, 'terminal' => $this->terminal()->uuid])
            ->assertUnprocessable()->assertJsonPath('code', 'user_cannot_sell');
        $this->asUser($staff, 'POST', $this->eventUrl('terminal-assignments'), ['user' => $staff->uuid, 'terminal' => $this->terminal()->uuid])->assertForbidden();
    }

    public function test_void_and_refund_follow_permissions(): void
    {
        $staff = $this->staff();
        $colleague = $this->staff();
        $manager = $this->manager();
        $sale = fn (User $u) => $this->buy([$this->line(500, 2, name: 'Burger '.uniqid())], $u);

        // Own sale, within the window: void (whole sale back, status cancelled).
        $own = $sale($staff);
        $key = self::key();
        $this->asUser($colleague, 'POST', $this->eventUrl('sales/'.$own.'/void'), [], self::key())->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('sales/'.$own.'/void'), ['reason' => 'verkeerde knop'], $key)
            ->assertCreated()->assertJsonPath('data.sale.status', 'cancelled')->assertJsonPath('data.refund.amount', 1000);
        $this->asUser($staff, 'POST', $this->eventUrl('sales/'.$own.'/void'), [], $key)->assertOk();
        $this->asUser($staff, 'POST', $this->eventUrl('sales/'.$own.'/void'), [], self::key())->assertStatus(409)->assertJsonPath('code', 'sale_not_voidable');
        $this->assertSame(5000, $this->available());

        // After the window the cashier can no longer void; staff can never refund.
        $late = $sale($staff);
        $this->travel(11)->minutes();
        $this->asUser($staff, 'POST', $this->eventUrl('sales/'.$late.'/void'), [], self::key())->assertStatus(409)->assertJsonPath('code', 'void_window_expired');
        $this->asUser($staff, 'POST', $this->eventUrl('sales/'.$late.'/refunds'), [], self::key())->assertForbidden();
        $this->asUser($staff, 'GET', $this->eventUrl('sales'))->assertForbidden();

        // The manager refunds one burger, then the rest.
        $this->asUser($manager, 'POST', $this->eventUrl('sales/'.$late.'/refunds'), ['items' => [['line' => 1, 'quantity' => 1]], 'reason' => 'koud'], self::key())
            ->assertCreated()->assertJsonPath('data.sale.status', 'partially_refunded')->assertJsonPath('data.refund.items.0.quantity', 1);
        $this->asUser($manager, 'POST', $this->eventUrl('sales/'.$late.'/refunds'), [], self::key())->assertCreated()->assertJsonPath('data.sale.status', 'refunded');
        $this->asUser($manager, 'POST', $this->eventUrl('sales/'.$late.'/void'), [], self::key())->assertStatus(409);
        $this->assertSame(5000, $this->available());

        // History: event-wide for the manager, per terminal for the cashier.
        $this->asUser($manager, 'GET', $this->eventUrl('sales'))->assertOk()->assertJsonCount(2, 'data');
        $this->asUser($manager, 'GET', $this->eventUrl('sales?status=cancelled'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
        $this->asUser($manager, 'GET', $this->eventUrl('sales?cashier='.$staff->uuid))->assertOk()->assertJsonCount(2, 'data');
        $this->asUser($staff, 'GET', $this->salesUrl())->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $late)->assertJsonPath('meta.totals.net', 0);
        $this->asUser($manager, 'GET', $this->eventUrl('finance/report'))->assertOk()
            ->assertJsonPath('data.sales.count', 2)->assertJsonPath('data.sales.cancelled', 1)->assertJsonPath('data.sales.refunded', 2000);
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    private function posUuid(): string
    {
        return PointOfSale::acrossTenants()->whereKey($this->terminal()->point_of_sale_id)->value('uuid');
    }
}
