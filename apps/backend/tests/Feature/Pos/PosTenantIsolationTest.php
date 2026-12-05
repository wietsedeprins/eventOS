<?php

namespace Tests\Feature\Pos;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Ledger\Models\LedgerPosting;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\TerminalAssignment;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/**
 * "Een gebruiker mag nooit gegevens van een andere organisatie raadplegen of wijzigen."
 * Every catalog, POS and sales endpoint is tried with the other organization's identifiers,
 * both through their own URL space and through ours.
 */
class PosTenantIsolationTest extends TestCase
{
    use InteractsWithPayments;

    public function test_another_organization_never_reaches_our_catalog_points_of_sale_or_sales(): void
    {
        $this->setUpCashless();
        $this->topUpOnline(5000);
        $admin = $this->member($this->org);
        $product = $this->product(400, name: 'Onze pils');
        $terminal = $this->terminal();
        $pos = PointOfSale::acrossTenants()->findOrFail($terminal->point_of_sale_id);
        $category = $this->asUser($admin, 'POST', $this->eventUrl('product-categories'), ['name' => 'Bieren'])->json('data.id');
        $cashier = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $cashier, SystemRoles::EVENT_STAFF);
        $assignment = $this->asUser($admin, 'POST', $this->eventUrl('terminal-assignments'), ['user' => $cashier->uuid, 'terminal' => $terminal->uuid])->json('data.id');
        $sale = $this->buy([['product' => $product->uuid, 'quantity' => 1]]);

        $other = $this->organization();
        $otherAdmin = $this->member($other);
        $otherEvent = $this->event($other, [], EventStatus::Live);
        $theirs = fn (string $path) => $this->eventUrl($path, $otherEvent);
        $ours = fn (string $path) => $this->eventUrl($path);
        $key = fn () => self::key();

        $reads = [
            'products/'.$product->uuid, 'products/'.$product->uuid.'/prices', 'points-of-sale/'.$pos->uuid,
            'points-of-sale/'.$pos->uuid.'/products', 'points-of-sale/'.$pos->uuid.'/terminals', 'sales/'.$sale,
            'pos/terminals/'.$terminal->uuid.'/catalog', 'pos/terminals/'.$terminal->uuid.'/sales',
        ];
        $writes = [
            ['PATCH', 'products/'.$product->uuid, ['name' => 'Overgenomen']],
            ['POST', 'products/'.$product->uuid.'/prices', ['amount' => 1]],
            ['POST', 'products/'.$product->uuid.'/deactivate', []],
            ['PATCH', 'product-categories/'.$category, ['name' => 'X']],
            ['DELETE', 'product-categories/'.$category, []],
            ['PATCH', 'points-of-sale/'.$pos->uuid, ['is_active' => false]],
            ['PUT', 'points-of-sale/'.$pos->uuid.'/products', ['products' => []]],
            ['POST', 'points-of-sale/'.$pos->uuid.'/terminals', ['name' => 'Spion']],
            ['PATCH', 'terminals/'.$terminal->uuid, ['status' => 'disabled']],
            ['DELETE', 'terminal-assignments/'.$assignment, []],
            ['POST', 'pos/terminals/'.$terminal->uuid.'/cart', ['items' => [['product' => $product->uuid, 'quantity' => 1]]]],
            ['POST', 'pos/terminals/'.$terminal->uuid.'/sales', ['wallet' => $this->wallet->uuid, 'items' => [['product' => $product->uuid, 'quantity' => 1]]]],
            ['POST', 'sales/'.$sale.'/void', []],
            ['POST', 'sales/'.$sale.'/refunds', []],
        ];

        foreach ([$theirs, $ours] as $space) {
            foreach ($reads as $path) {
                $this->asUser($otherAdmin, 'GET', $space($path))->assertNotFound();
            }
            foreach ($writes as [$method, $path, $body]) {
                $this->asUser($otherAdmin, $method, $space($path), $body, $key())->assertNotFound();
            }
        }
        foreach (['products', 'product-categories', 'points-of-sale', 'terminal-assignments', 'sales', 'pos/terminals'] as $path) {
            $this->asUser($otherAdmin, 'GET', $ours($path))->assertNotFound();
            $this->asUser($otherAdmin, 'GET', $theirs($path))->assertOk()->assertJsonCount(0, 'data');
        }

        // Their own catalog cannot pull in our product, point of sale or users.
        $theirPos = $this->asUser($otherAdmin, 'POST', $theirs('points-of-sale'), ['name' => 'Bar', 'type' => 'bar', 'terminals' => 1])->assertCreated()->json('data');
        $this->asUser($otherAdmin, 'PUT', $theirs('points-of-sale/'.$theirPos['id'].'/products'), ['products' => [$product->uuid]])->assertNotFound();
        $this->asUser($otherAdmin, 'PUT', $theirs('points-of-sale/'.$theirPos['id'].'/products/'.$product->uuid))->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('products'), ['name' => 'X', 'vat_rate' => '21', 'price' => 100, 'category' => $category])->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('products'), ['name' => 'Y', 'vat_rate' => '21', 'price' => 100, 'points_of_sale' => [$pos->uuid]])->assertNotFound();
        $theirProduct = $this->asUser($otherAdmin, 'POST', $theirs('products'), ['name' => 'Z', 'vat_rate' => '21', 'price' => 100])->json('data.id');
        $this->asUser($otherAdmin, 'POST', $theirs('products/'.$theirProduct.'/prices'), ['amount' => 50, 'point_of_sale' => $pos->uuid])->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('terminal-assignments'), ['user' => $cashier->uuid, 'terminal' => $theirPos['terminals'][0]['id']])->assertNotFound();
        // … nor sell to our wallet on their terminal, nor sell our product there.
        $this->asUser($otherAdmin, 'POST', $theirs('pos/terminals/'.$theirPos['terminals'][0]['id'].'/sales'), ['wallet' => $this->wallet->uuid, 'items' => [['product' => $theirProduct, 'quantity' => 1]]], $key())->assertNotFound();
        $this->asUser($otherAdmin, 'POST', $theirs('pos/terminals/'.$theirPos['terminals'][0]['id'].'/cart'), ['items' => [['product' => $product->uuid, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonPath('code', 'product_unavailable');

        // Nothing of ours changed; nothing was booked for them on our wallet.
        $this->assertSame(4600, $this->available());
        $this->assertSame(1, Sale::acrossTenants()->where('organization_id', $this->org->id)->count());
        $this->assertSame(0, Sale::acrossTenants()->where('organization_id', $other->id)->count());
        $this->assertSame('Onze pils', Product::acrossTenants()->findOrFail($product->id)->name);
        $this->assertSame(1, ProductPrice::acrossTenants()->where('product_id', $product->id)->count());
        $this->assertTrue((bool) PointOfSale::acrossTenants()->findOrFail($pos->id)->is_active);
        $this->assertNull(TerminalAssignment::acrossTenants()->where('uuid', $assignment)->value('revoked_at'));
        $this->assertSame(0, LedgerPosting::acrossTenants()->where('organization_id', $other->id)->count());
    }

    public function test_identifiers_of_another_event_of_the_same_organization_are_not_found(): void
    {
        $this->setUpCashless();
        $this->topUpOnline(5000);
        $admin = $this->member($this->org);
        $product = $this->product(400);
        $sale = $this->buy([['product' => $product->uuid, 'quantity' => 1]]);
        $second = $this->event($this->org, [], EventStatus::Live);
        $secondTerminal = $this->terminal($second);

        $this->asUser($admin, 'GET', $this->eventUrl('products/'.$product->uuid, $second))->assertNotFound();
        $this->asUser($admin, 'GET', $this->eventUrl('sales/'.$sale, $second))->assertNotFound();
        $this->asUser($admin, 'GET', $this->eventUrl('pos/terminals/'.$this->terminal()->uuid.'/catalog', $second))->assertNotFound();
        // Our product is not sold at the other event's bar, and our wallet does not belong there.
        $this->asUser($admin, 'POST', $this->eventUrl('pos/terminals/'.$secondTerminal->uuid.'/cart', $second), ['items' => [['product' => $product->uuid, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonPath('code', 'product_unavailable');
        $this->asUser($admin, 'POST', $this->salesUrl($secondTerminal, $second), ['wallet' => $this->wallet->uuid, 'items' => [$this->line(100, event: $second)]], self::key())->assertNotFound();
        $this->assertSame(4600, $this->available());
    }
}
