<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\InsufficientFunds;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\SaleItem;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Checks out a cart at a terminal and pays it with a wallet.
 *
 * One database transaction; lock order wallet → terminal → products (shared) → prices:
 *  - the wallet lock serializes sales, top-ups and refunds on one wallet, so each sale sees the
 *    balance the previous one left (no overspending under concurrency);
 *  - the terminal lock hands out gap-free receipt numbers per terminal;
 *  - shared locks on the products serialize a sale with a concurrent price change.
 *
 * Idempotent on the Idempotency-Key (unique per organization): a retry of the same request
 * returns the original sale (also after a later price change); the same key with another
 * wallet, terminal or cart is refused (422 idempotency_key_reused). With expected_total the
 * terminal states the total it showed to the customer: if the server price differs, the sale
 * is refused (409 price_changed) and nothing is charged.
 *
 * Booking: D 2100.W (gross) / C 4000 (net) + C 2400 (VAT) + C 2200 (deposits).
 */
final class RecordSale
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
        private readonly BuildCart $cart,
    ) {}

    /**
     * @param  list<array{product: string, quantity: int}>  $items
     * @return array{sale: Sale, created: bool}
     */
    public function __invoke(Terminal $terminal, Wallet $wallet, array $items, string $idempotencyKey, User $user, ?int $expectedTotal = null): array
    {
        $hash = self::requestHash($wallet, $terminal, $items);

        $result = DB::transaction(function () use ($terminal, $wallet, $items, $idempotencyKey, $user, $expectedTotal, $hash): array {
            /** @var Wallet $lockedWallet */
            $lockedWallet = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $existing = Sale::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ($existing->request_hash !== $hash) {
                    throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een andere verkoop.', 422);
                }

                return ['sale' => $existing, 'created' => false];
            }

            /** @var Terminal $lockedTerminal */
            $lockedTerminal = Terminal::query()->whereKey($terminal->id)->lockForUpdate()->firstOrFail();
            /** @var PointOfSale $pointOfSale */
            $pointOfSale = PointOfSale::query()->findOrFail($lockedTerminal->point_of_sale_id);
            /** @var Event $event */
            $event = Event::query()->findOrFail($lockedTerminal->event_id);

            if (! $lockedTerminal->isActive() || ! $pointOfSale->is_active) {
                throw new DomainRuleViolation('terminal_inactive', 'Deze terminal of dit verkooppunt is gedeactiveerd.');
            }
            if (! in_array($event->status, [EventStatus::Published, EventStatus::Live], true)) {
                throw new DomainRuleViolation('event_not_open', 'Verkopen kan enkel voor een gepubliceerd of lopend evenement.');
            }
            if ($lockedWallet->event_id !== $event->id) {
                throw new DomainRuleViolation('wallet_not_for_event', 'Deze wallet hoort niet bij dit evenement.', 422);
            }
            if (! $lockedWallet->isActive()) {
                throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
            }

            $cart = ($this->cart)($lockedTerminal, $items, lock: true);

            if ($expectedTotal !== null && $expectedTotal !== $cart['amount']) {
                throw new DomainRuleViolation('price_changed', 'De prijzen zijn gewijzigd. Bevestig het nieuwe totaal met de klant.', 409, [
                    'expected_total' => $expectedTotal,
                    'amount' => $cart['amount'],
                    'lines' => array_map(fn (array $l) => [
                        'product' => $l['product']->uuid, 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'line_total' => $l['line_total'],
                    ], $cart['lines']),
                ]);
            }

            $available = (int) WalletAccount::query()->where('wallet_id', $lockedWallet->id)->where('type', WalletAccount::AVAILABLE)->value('balance');
            if ($available < $cart['amount']) {
                throw new InsufficientFunds;
            }

            $number = $lockedTerminal->last_sale_number + 1;
            $lockedTerminal->forceFill(['last_sale_number' => $number, 'last_used_at' => now()])->save();

            $sale = new Sale([
                'event_id' => $event->id,
                'point_of_sale_id' => $pointOfSale->id,
                'terminal_id' => $lockedTerminal->id,
                'number' => $number,
                'wallet_id' => $lockedWallet->id,
                'user_id' => $user->id,
                'amount' => $cart['amount'],
                'vat_amount' => $cart['vat'],
                'deposit_amount' => $cart['deposit'],
                'currency' => $lockedWallet->currency,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $hash,
            ]);
            $sale->uuid = $sale->newUniqueId();

            $draft = (new JournalEntryDraft($event, 'sale', 'sale', $sale->uuid, "Verkoop {$pointOfSale->name} / {$lockedTerminal->name} #{$number}"))
                ->debit(AccountCode::WalletCredit, $cart['amount'], $lockedWallet)
                ->by('user', $user->uuid);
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

            return ['sale' => $sale, 'created' => true];
        }, 3);

        if ($result['created']) {
            $this->audit->record('sale.recorded', $result['sale'], [
                'terminal' => $terminal->uuid, 'wallet' => $wallet->uuid, 'amount' => $result['sale']->amount, 'number' => $result['sale']->number,
            ], null, $user);
        }

        return $result;
    }

    /** @param  list<array{product: string, quantity: int}>  $items */
    public static function requestHash(Wallet $wallet, Terminal $terminal, array $items): string
    {
        $cart = [];
        foreach ($items as $item) {
            $uuid = strtolower((string) $item['product']);
            $cart[$uuid] = ($cart[$uuid] ?? 0) + (int) $item['quantity'];
        }
        ksort($cart);

        return hash('sha256', json_encode([$wallet->uuid, $terminal->uuid, $cart], JSON_THROW_ON_ERROR));
    }
}
