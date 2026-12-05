<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\InsufficientFunds;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Wallet\Models\Purchase;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records a sale paid with a wallet (online POS).
 *
 * The wallet row is locked first, so concurrent purchases on one wallet are serialized and
 * each one sees the balance left by the previous one; the ledger refuses a negative wallet
 * as a second line of defence and the database CHECK as a third. Idempotent on the POS's
 * Idempotency-Key (unique per organization).
 *
 * Prices include VAT. Per line: total = quantity × unit_price; VAT = total × rate / (100 + rate),
 * rounded half-to-even to the cent. Deposits (statiegeld) carry no VAT and go to 2200.
 * Booking: D 2100.W (gross) / C 4000 (net) + C 2400 (VAT) + C 2200 (deposits).
 */
final class RecordPurchase
{
    public const VAT_RATES = ['0', '6', '12', '21'];

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{description: string, quantity: int, unit_price: int, vat_rate: string|int, deposit?: int}>  $lines
     * @return array{purchase: Purchase, created: bool}
     */
    public function __invoke(Event $event, Wallet $wallet, array $lines, string $idempotencyKey, ?User $user, ?string $pointOfSale = null): array
    {
        $computed = self::compute($lines);

        $result = DB::transaction(function () use ($event, $wallet, $computed, $idempotencyKey, $user, $pointOfSale): array {
            /** @var Wallet $locked */
            $locked = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $existing = Purchase::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ($existing->wallet_id !== $locked->id || $existing->amount !== $computed['amount']) {
                    throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een andere aankoop.', 422);
                }

                return ['purchase' => $existing, 'created' => false];
            }

            if ($locked->event_id !== $event->id) {
                throw new DomainRuleViolation('wallet_not_for_event', 'Deze wallet hoort niet bij dit evenement.', 422);
            }
            if (! $locked->isActive()) {
                throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
            }
            if (! in_array($event->status, [EventStatus::Published, EventStatus::Live], true)) {
                throw new DomainRuleViolation('event_not_open', 'Verkopen kan enkel voor een gepubliceerd of lopend evenement.');
            }

            $available = (int) WalletAccount::query()->where('wallet_id', $locked->id)->where('type', WalletAccount::AVAILABLE)->value('balance');
            if ($available < $computed['amount']) {
                throw new InsufficientFunds;
            }

            $purchase = new Purchase([
                'event_id' => $event->id,
                'wallet_id' => $locked->id,
                'amount' => $computed['amount'],
                'vat_amount' => $computed['vat'],
                'deposit_amount' => $computed['deposit'],
                'currency' => $locked->currency,
                'lines' => $computed['lines'],
                'idempotency_key' => $idempotencyKey,
                'point_of_sale' => $pointOfSale !== null ? Str::limit($pointOfSale, 80, '') : null,
                'recorded_by_user_id' => $user?->id,
            ]);
            $purchase->uuid = $purchase->newUniqueId();

            $draft = (new JournalEntryDraft($event, 'sale', 'purchase', $purchase->uuid, 'Aankoop'.($pointOfSale ? ' – '.Str::limit($pointOfSale, 60, '') : '')))
                ->debit(AccountCode::WalletCredit, $computed['amount'], $locked)
                ->by($user !== null ? 'user' : 'system', $user?->uuid);
            if ($computed['net'] > 0) {
                $draft->credit(AccountCode::Revenue, $computed['net']);
            }
            if ($computed['vat'] > 0) {
                $draft->credit(AccountCode::VatPayable, $computed['vat']);
            }
            if ($computed['deposit'] > 0) {
                $draft->credit(AccountCode::DepositLiability, $computed['deposit']);
            }

            $purchase->journal_entry_id = $this->ledger->post($draft)->id;
            $purchase->save();

            return ['purchase' => $purchase, 'created' => true];
        }, 3);

        if ($result['created']) {
            $this->audit->record('purchase.recorded', $result['purchase'], ['wallet' => $wallet->uuid, 'amount' => $result['purchase']->amount], null, $user);
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{lines: list<array<string, mixed>>, amount: int, net: int, vat: int, deposit: int}
     */
    public static function compute(array $lines): array
    {
        $out = [];
        $net = $vat = $deposit = 0;
        foreach ($lines as $line) {
            $quantity = (int) $line['quantity'];
            $rate = (string) $line['vat_rate'];
            $total = $quantity * (int) $line['unit_price'];
            $lineVat = self::roundHalfEven($total * (int) $rate, 100 + (int) $rate);
            $lineDeposit = $quantity * (int) ($line['deposit'] ?? 0);

            $out[] = [
                'description' => (string) $line['description'],
                'quantity' => $quantity,
                'unit_price' => (int) $line['unit_price'],
                'vat_rate' => $rate,
                'deposit' => (int) ($line['deposit'] ?? 0),
                'total' => $total + $lineDeposit,
                'vat' => $lineVat,
            ];
            $net += $total - $lineVat;
            $vat += $lineVat;
            $deposit += $lineDeposit;
        }

        $amount = $net + $vat + $deposit;
        if ($amount <= 0) {
            throw new DomainRuleViolation('empty_purchase', 'Een aankoop moet een positief bedrag hebben.', 422);
        }

        return ['lines' => $out, 'amount' => $amount, 'net' => $net, 'vat' => $vat, 'deposit' => $deposit];
    }

    /** Integer division numerator/denominator rounded half to even (banker's rounding). */
    public static function roundHalfEven(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator - $quotient * $denominator;
        $twice = 2 * $remainder;

        if ($twice > $denominator || ($twice === $denominator && $quotient % 2 !== 0)) {
            $quotient++;
        }

        return $quotient;
    }
}
