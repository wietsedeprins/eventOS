<?php

namespace Tests\Feature\Pos;

use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Pos\Models\PointOfSale;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    public function test_a_manager_builds_the_catalog_with_categories_prices_and_vat(): void
    {
        $admin = $this->member($this->org);
        $bar = $this->asUser($admin, 'POST', $this->eventUrl('points-of-sale'), ['name' => 'Hoofdbar', 'type' => 'bar', 'terminals' => 2])
            ->assertCreated()->assertJsonPath('data.type_label', 'Bar')->assertJsonCount(2, 'data.terminals')->json('data.id');
        $drinks = $this->asUser($admin, 'POST', $this->eventUrl('product-categories'), ['name' => 'Dranken', 'sort_order' => 1])->assertCreated()->json('data.id');
        $this->asUser($admin, 'POST', $this->eventUrl('product-categories'), ['name' => 'Dranken'])->assertUnprocessable()->assertJsonValidationErrors('name');

        $product = $this->asUser($admin, 'POST', $this->eventUrl('products'), [
            'name' => 'Pils 25cl', 'sku' => 'PILS-25', 'category' => $drinks, 'vat_rate' => '21', 'deposit_amount' => 100, 'price' => 350, 'points_of_sale' => [$bar],
        ])->assertCreated()
            ->assertJsonPath('data.price', 350)->assertJsonPath('data.vat_rate', '21')->assertJsonPath('data.deposit_amount', 100)
            ->assertJsonPath('data.category', $drinks)->assertJsonPath('data.points_of_sale', [$bar])->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->asUser($admin, 'POST', $this->eventUrl('products'), ['name' => 'Fout', 'vat_rate' => '19', 'price' => 100])->assertUnprocessable()->assertJsonValidationErrors('vat_rate');
        $this->asUser($admin, 'POST', $this->eventUrl('products'), ['name' => 'Zonder prijs', 'vat_rate' => '6'])->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->asUser($admin, 'PATCH', $this->eventUrl('products/'.$product), ['name' => 'Pils 33cl', 'vat_rate' => '12'])->assertOk()
            ->assertJsonPath('data.name', 'Pils 33cl')->assertJsonPath('data.vat_rate', '12')->assertJsonPath('data.price', 350);

        $this->asUser($admin, 'GET', $this->eventUrl('products?category='.$drinks))->assertOk()->assertJsonCount(1, 'data');
        $this->asUser($admin, 'GET', $this->eventUrl('product-categories'))->assertOk()->assertJsonPath('data.0.products_count', 1);
        $this->asUser($admin, 'DELETE', $this->eventUrl('product-categories/'.$drinks))->assertStatus(409)->assertJsonPath('code', 'category_not_empty');
    }

    public function test_a_price_change_closes_the_old_price_and_keeps_history(): void
    {
        $admin = $this->member($this->org);
        $product = $this->product(300, name: 'Cola');
        $url = $this->eventUrl('products/'.$product->uuid.'/prices');

        $this->travel(1)->minutes();
        $this->asUser($admin, 'POST', $url, ['amount' => 320])->assertCreated()->assertJsonPath('data.amount', 320)->assertJsonPath('data.valid_until', null);
        $this->asUser($admin, 'POST', $url, ['amount' => 320])->assertCreated(); // same price: no new period

        $history = $this->asUser($admin, 'GET', $url)->assertOk()->json('data');
        $this->assertSame([320, 300], array_column($history, 'amount'));
        $this->assertSame($history[0]['valid_from'], $history[1]['valid_until'], 'periods are back to back');
        $this->assertSame(2, ProductPrice::acrossTenants()->where('product_id', $product->id)->count());
        $this->asUser($admin, 'GET', $this->eventUrl('products/'.$product->uuid))->assertJsonPath('data.price', 320);
    }

    public function test_a_point_of_sale_can_override_the_price(): void
    {
        $admin = $this->member($this->org);
        $product = $this->product(300, name: 'Water');
        $vip = $this->asUser($admin, 'POST', $this->eventUrl('points-of-sale'), ['name' => 'VIP-bar', 'type' => 'bar', 'terminals' => 1])->json('data');
        $this->asUser($admin, 'PUT', $this->eventUrl('points-of-sale/'.$vip['id'].'/products/'.$product->uuid))->assertNoContent();
        $this->asUser($admin, 'POST', $this->eventUrl('products/'.$product->uuid.'/prices'), ['amount' => 450, 'point_of_sale' => $vip['id']])->assertCreated();

        $this->asUser($admin, 'GET', $this->eventUrl('products/'.$product->uuid))->assertJsonPath('data.price', 300)
            ->assertJsonPath('data.price_overrides', [['point_of_sale' => $vip['id'], 'amount' => 450]]);

        $quote = fn (string $terminal) => $this->asUser($admin, 'POST', $this->eventUrl('pos/terminals/'.$terminal.'/cart'), ['items' => [['product' => $product->uuid, 'quantity' => 2]]])->assertOk()->json('data.amount');
        $this->assertSame(600, $quote($this->terminal()->uuid));
        $this->assertSame(900, $quote($vip['terminals'][0]['id']));

        $this->asUser($admin, 'DELETE', $this->eventUrl('products/'.$product->uuid.'/prices/points-of-sale/'.$vip['id']))->assertOk()->assertJsonPath('data.price_overrides', []);
        $this->assertSame(600, $quote($vip['terminals'][0]['id']));
    }

    public function test_deactivated_unlinked_or_hidden_products_cannot_be_sold(): void
    {
        $this->topUpOnline(5000);
        $admin = $this->member($this->org);
        $product = $this->product(500, name: 'Hotdog');
        $catalog = fn () => array_column($this->asUser($admin, 'GET', $this->eventUrl('pos/terminals/'.$this->terminal()->uuid.'/catalog'))->assertOk()->json('data.products'), 'name');
        $bar = PointOfSale::acrossTenants()->whereKey($this->terminal()->point_of_sale_id)->value('uuid');
        $sell = fn () => $this->asUser($admin, 'POST', $this->salesUrl(), ['wallet' => $this->wallet->uuid, 'items' => [['product' => $product->uuid, 'quantity' => 1]]], self::key());

        $this->assertSame(['Hotdog'], $catalog());
        $this->asUser($admin, 'POST', $this->eventUrl('products/'.$product->uuid.'/deactivate'))->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame([], $catalog());
        $sell()->assertUnprocessable()->assertJsonPath('code', 'product_unavailable');

        $this->asUser($admin, 'POST', $this->eventUrl('products/'.$product->uuid.'/activate'))->assertOk()->assertJsonPath('data.is_active', true);
        $category = $this->asUser($admin, 'POST', $this->eventUrl('product-categories'), ['name' => 'Eten'])->json('data.id');
        $this->asUser($admin, 'PATCH', $this->eventUrl('products/'.$product->uuid), ['category' => $category])->assertOk();
        $this->asUser($admin, 'PATCH', $this->eventUrl('product-categories/'.$category), ['is_active' => false])->assertOk();
        $this->assertSame([], $catalog());
        $sell()->assertUnprocessable()->assertJsonPath('code', 'product_unavailable');
        $this->asUser($admin, 'PATCH', $this->eventUrl('product-categories/'.$category), ['is_active' => true])->assertOk();

        $this->asUser($admin, 'DELETE', $this->eventUrl('points-of-sale/'.$bar.'/products/'.$product->uuid))->assertNoContent();
        $sell()->assertUnprocessable()->assertJsonPath('code', 'product_not_sold_here');

        $this->asUser($admin, 'PUT', $this->eventUrl('points-of-sale/'.$bar.'/products'), ['products' => [$product->uuid]])->assertOk()->assertJsonCount(1, 'data');
        $sell()->assertCreated();
        $this->assertSame(4500, $this->available());
    }

    public function test_staff_can_read_the_catalog_but_not_change_it(): void
    {
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $staff, SystemRoles::EVENT_STAFF);
        $product = $this->product(300);

        $this->asUser($staff, 'GET', $this->eventUrl('products'))->assertOk();
        $this->asUser($staff, 'GET', $this->eventUrl('product-categories'))->assertOk();
        $this->asUser($staff, 'POST', $this->eventUrl('products'), ['name' => 'X', 'vat_rate' => '21', 'price' => 1])->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('products/'.$product->uuid.'/prices'), ['amount' => 1])->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('products/'.$product->uuid.'/deactivate'))->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('product-categories'), ['name' => 'X'])->assertForbidden();
        $this->asUser($staff, 'GET', $this->eventUrl('points-of-sale'))->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('points-of-sale'), ['name' => 'X', 'type' => 'bar'])->assertForbidden();
    }
}
