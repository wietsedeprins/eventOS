<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\SaleItem;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\Support\SaleCalculator;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Support\Carbon;

/**
 * Books an offline payment as a sale (channel offline). Must run inside the caller's
 * transaction with the wallet locked.
 *
 *   from the allocation:      D 2110.W (gross) / C 4000 (net) + C 2400 (VAT) + C 2200 (deposits)
 *   from available credit:    D 2100.W instead (organizer accepts a conflict outside the allocation)
 */
final class BookOfflineSale
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * @param  list<array{product: string, price: string, qty: int, unit: int, vat: string, deposit: int}>  $lines
     * @return array{error: string}|array{lines: list<array<string, mixed>>, amount: int, net: int, vat: int, deposit: int}
     */
    public static function priceLines(Terminal $terminal, array $lines, Carbon $authorizedAt, int $graceMinutes): array
    {
        $products = Product::query()->where('event_id', $terminal->event_id)->whereIn('uuid', array_column($lines, 'product'))->get()->keyBy('uuid');
        $prices = ProductPrice::query()->whereIn('uuid', array_column($lines, 'price'))->get()->keyBy('uuid');

        $input = [];
        foreach ($lines as $line) {
            /** @var Product|null $product */
            $product = $products->get($line['product']);
            /** @var ProductPrice|null $price */
            $price = $prices->get($line['price']);
            // The price must be one the local server could legitimately have had in its signed
            // config: this product, this point of sale (or the default), already existing at
            // authorization time (created_at, not valid_from: like an online sale, the current
            // price applies from the moment it is set) and not closed — or closed only recently
            // (the server may not have heard of the change yet).
            if ($product === null || $price === null || $price->product_id !== $product->id
                || ($price->point_of_sale_id !== null && $price->point_of_sale_id !== $terminal->point_of_sale_id)
                || $price->amount !== $line['unit'] || $product->vat_rate !== $line['vat'] || $product->deposit_amount !== $line['deposit']
                || ($price->created_at !== null && $price->created_at->greaterThan($authorizedAt->copy()->addMinutes(5)))
                || ($price->valid_until !== null && $price->valid_until->lessThan($authorizedAt->copy()->subMinutes($graceMinutes)))) {
                return ['error' => 'price_mismatch'];
            }
            $input[] = ['description' => $product->name, 'quantity' => $line['qty'], 'unit_price' => $line['unit'], 'vat_rate' => $line['vat'], 'deposit' => $line['deposit'], 'product' => $product, 'price' => $price];
        }

        $computed = SaleCalculator::compute($input);
        foreach ($computed['lines'] as $i => $l) {
            $computed['lines'][$i] = $l + ['product' => $input[$i]['product'], 'price' => $input[$i]['price']];
        }

        return $computed;
    }

    /** @param  array{lines: list<array<string, mixed>>, amount: int, net: int, vat: int, deposit: int}  $cart */
    public function __invoke(string $txUuid, Wallet $wallet, Terminal $terminal, array $cart, Carbon $authorizedAt, bool $fromAllocation, string $actorType, ?string $actorUuid, ?int $userId = null): Sale
    {
        /** @var Terminal $lockedTerminal */
        $lockedTerminal = Terminal::query()->whereKey($terminal->id)->lockForUpdate()->firstOrFail();
        /** @var PointOfSale $pointOfSale */
        $pointOfSale = PointOfSale::query()->findOrFail($lockedTerminal->point_of_sale_id);
        /** @var Event $event */
        $event = Event::query()->findOrFail($lockedTerminal->event_id);

        $number = $lockedTerminal->last_sale_number + 1;
        $lockedTerminal->forceFill(['last_sale_number' => $number, 'last_used_at' => now()])->save();

        $sale = new Sale([
            'event_id' => $event->id,
            'point_of_sale_id' => $pointOfSale->id,
            'terminal_id' => $lockedTerminal->id,
            'number' => $number,
            'wallet_id' => $wallet->id,
            'user_id' => $userId,
            'amount' => $cart['amount'],
            'vat_amount' => $cart['vat'],
            'deposit_amount' => $cart['deposit'],
            'currency' => $wallet->currency,
            'channel' => 'offline',
            'idempotency_key' => 'offline:'.$txUuid,
            'request_hash' => hash('sha256', 'offline:'.$txUuid),
        ]);
        $sale->uuid = $sale->newUniqueId();

        $draft = (new JournalEntryDraft($event, 'sale', 'offline_transaction', $txUuid, "Offline verkoop {$pointOfSale->name} / {$lockedTerminal->name} #{$number}", $authorizedAt))
            ->debit($fromAllocation ? AccountCode::OfflineReserved : AccountCode::WalletCredit, $cart['amount'], $wallet)
            ->by($actorType, $actorUuid);
        if ($cart['net'] > 0) {
            $draft->credit(AccountCode::Revenue, $cart['net']);
        }
        if ($cart['vat'] > 0) {
            $draft->credit(AccountCode::VatPayable, $cart['vat']);
        }
        if ($cart['deposit'] > 0) {
            $draft->credit(AccountCode::DepositLiability, $cart['deposit']);
        }
        $sale->journal_entry_id = $this->ledger->post($draft)->id;
        $sale->save();

        foreach ($cart['lines'] as $line) {
            SaleItem::query()->create([
                'sale_id' => $sale->id,
                'product_id' => $line['product']->id,
                'product_price_id' => $line['price']->id,
                'description' => $line['description'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'vat_rate' => $line['vat_rate'],
                'deposit' => $line['deposit'],
                'line_total' => $line['line_total'],
                'vat_amount' => $line['vat_amount'],
            ]);
        }

        return $sale;
    }
}
