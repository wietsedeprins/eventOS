<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Actions;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\Support\SaleCalculator;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Turns a cart ([{product uuid, quantity}]) into priced receipt lines for a terminal.
 *
 * Prices always come from the server, never from the client: the price in force for the
 * product at the terminal's point of sale (override first, then the default price). The
 * product must be active, in an active category (or none) and linked to the point of sale.
 * Repeated products are merged into one line.
 *
 * With $lock (inside the sale transaction) the product rows are read with a shared lock and
 * prices with locking reads, so a concurrent price change waits for the sale or vice versa.
 */
final class BuildCart
{
    public const MAX_LINES = 50;

    public const MAX_QUANTITY = 100;

    /**
     * @param  list<array{product: string, quantity: int}>  $items
     * @return array{lines: list<array<string, mixed>>, amount: int, net: int, vat: int, deposit: int}
     */
    public function __invoke(Terminal $terminal, array $items, bool $lock = false): array
    {
        $quantities = [];
        foreach ($items as $item) {
            $uuid = strtolower((string) $item['product']);
            $quantities[$uuid] = ($quantities[$uuid] ?? 0) + (int) $item['quantity'];
        }
        if ($quantities === [] || count($quantities) > self::MAX_LINES) {
            throw new DomainRuleViolation('invalid_cart', 'Het winkelmandje moet tussen 1 en '.self::MAX_LINES.' producten bevatten.', 422);
        }
        foreach ($quantities as $quantity) {
            if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
                throw new DomainRuleViolation('invalid_quantity', 'Een hoeveelheid ligt tussen 1 en '.self::MAX_QUANTITY.'.', 422);
            }
        }

        $products = Product::query()
            ->with('category')
            ->where('event_id', $terminal->event_id)
            ->whereIn('uuid', array_keys($quantities))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get()
            ->keyBy('uuid');

        $linked = DB::table('point_of_sale_products')
            ->where('point_of_sale_id', $terminal->point_of_sale_id)
            ->whereIn('product_id', $products->pluck('id'))
            ->pluck('product_id')
            ->all();

        $prices = ProductPrice::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->whereNull('valid_until')
            ->where(fn ($q) => $q->whereNull('point_of_sale_id')->orWhere('point_of_sale_id', $terminal->point_of_sale_id))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get()
            ->sortBy(fn (ProductPrice $p) => $p->point_of_sale_id === null ? 1 : 0) // override first
            ->unique('product_id')
            ->keyBy('product_id');

        $lines = [];
        foreach ($quantities as $uuid => $quantity) {
            /** @var Product|null $product */
            $product = $products->get($uuid);
            if ($product === null || ! $product->is_active || ($product->category !== null && ! $product->category->is_active)) {
                throw new DomainRuleViolation('product_unavailable', 'Een product in het winkelmandje bestaat niet of is niet actief.', 422, ['product' => $uuid]);
            }
            if (! in_array($product->id, $linked, true)) {
                throw new DomainRuleViolation('product_not_sold_here', "\"{$product->name}\" wordt niet verkocht aan dit verkooppunt.", 422, ['product' => $uuid]);
            }
            /** @var ProductPrice|null $price */
            $price = $prices->get($product->id);
            if ($price === null) {
                throw new DomainRuleViolation('price_missing', "\"{$product->name}\" heeft geen prijs.", 422, ['product' => $uuid]);
            }

            $lines[] = [
                'product' => $product,
                'price' => $price,
                'description' => $product->name,
                'quantity' => $quantity,
                'unit_price' => $price->amount,
                'vat_rate' => $product->vat_rate,
                'deposit' => $product->deposit_amount,
            ];
        }

        $computed = SaleCalculator::compute($lines);
        foreach ($computed['lines'] as $i => $line) {
            $computed['lines'][$i] = $line + ['product' => $lines[$i]['product'], 'price' => $lines[$i]['price']];
        }

        return $computed;
    }
}
