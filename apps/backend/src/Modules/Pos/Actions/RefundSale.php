<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Ledger\Models\LedgerPosting;
use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Enums\RefundType;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Pos\Enums\SaleStatus;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\SaleItem;
use EventOS\Modules\Pos\Support\SaleCalculator;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives (part of) a sale back to the wallet.
 *
 *  - void: the cashier cancels a whole, untouched sale (status cancelled);
 *  - refund of lines: [{line, quantity}] (line = 1-based position on the receipt);
 *  - refund of everything that is left (items null).
 *
 * The amount of a line refund is exact: quantity × (unit price + deposit). Its VAT is
 * vat(units refunded so far + quantity) − vat(units refunded so far), where the full line
 * always takes the VAT stored on it, so a line refunded in steps never loses or gains a cent.
 * A first refund of a whole sale is a counter-entry of the sale entry (LedgerService::reverse);
 * otherwise D 4000 (net) / D 2400 (VAT) / D 2200 (deposits), C 2100.W.
 *
 * Lock order wallet → sale (same as RecordSale); idempotent on the Idempotency-Key. Allowed on
 * a blocked wallet (a correction: the credit stays frozen in the wallet).
 */
final class RefundSale
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{line: int, quantity: int}>|null  $items
     * @return array{refund: Refund, created: bool}
     */
    public function __invoke(Sale $sale, ?array $items, string $idempotencyKey, User $user, ?string $reason = null, bool $void = false): array
    {
        $requested = $items === null ? null : self::normalize($items);

        $result = DB::transaction(function () use ($sale, $requested, $idempotencyKey, $user, $reason, $void): array {
            /** @var Wallet $wallet */
            $wallet = Wallet::query()->whereKey($sale->wallet_id)->lockForUpdate()->firstOrFail();
            /** @var Sale $locked */
            $locked = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            $existing = Refund::query()->where('wallet_id', $wallet->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                $same = $existing->sale_id === $locked->id
                    && ($requested === null || self::normalize(array_map(fn (array $i) => ['line' => $i['line'], 'quantity' => $i['quantity']], $existing->items ?? [])) === $requested);
                if (! $same) {
                    throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een andere terugbetaling.', 422);
                }

                return ['refund' => $existing, 'created' => false];
            }

            if ($void && ($locked->status !== SaleStatus::Completed || $locked->refunded_amount > 0)) {
                throw new DomainRuleViolation('sale_not_voidable', 'Enkel een volledige, nog niet terugbetaalde verkoop kan geannuleerd worden.');
            }
            if ($locked->refundable() <= 0) {
                throw new DomainRuleViolation('sale_already_refunded', 'Deze verkoop werd al volledig terugbetaald.');
            }

            /** @var list<SaleItem> $lines */
            $lines = array_values($locked->items()->lockForUpdate()->get()->all());
            $legacyAmountRefunds = Refund::query()->where('sale_id', $locked->id)->whereNull('items')->exists();

            // Which units to refund per line (1-based).
            $take = [];
            if ($requested === null) {
                foreach ($lines as $i => $line) {
                    if ($line->quantity > $line->refunded_quantity) {
                        $take[$i + 1] = $line->quantity - $line->refunded_quantity;
                    }
                }
            } else {
                if ($legacyAmountRefunds) {
                    throw new DomainRuleViolation('refund_by_items_unavailable', 'Deze verkoop werd eerder per bedrag terugbetaald; enkel een volledige terugbetaling van het resterende bedrag is nog mogelijk.');
                }
                foreach ($requested as $lineNumber => $quantity) {
                    $line = $lines[$lineNumber - 1] ?? null;
                    if ($line === null) {
                        throw new DomainRuleViolation('unknown_line', "Regel {$lineNumber} bestaat niet op dit ticket.", 422);
                    }
                    if ($quantity > $line->quantity - $line->refunded_quantity) {
                        throw new DomainRuleViolation('refund_exceeds_line', "Van regel {$lineNumber} kunnen nog maximaal ".($line->quantity - $line->refunded_quantity).' stuks teruggegeven worden.', 422);
                    }
                    $take[$lineNumber] = $quantity;
                }
            }

            $parts = [AccountCode::Revenue->value => 0, AccountCode::VatPayable->value => 0, AccountCode::DepositLiability->value => 0];
            $refundedItems = [];
            foreach ($take as $lineNumber => $quantity) {
                $line = $lines[$lineNumber - 1];
                $before = SaleCalculator::vatOfUnits($line->refunded_quantity, $line->quantity, $line->unit_price, $line->vat_rate, $line->vat_amount);
                $after = SaleCalculator::vatOfUnits($line->refunded_quantity + $quantity, $line->quantity, $line->unit_price, $line->vat_rate, $line->vat_amount);
                $vat = $after - $before;
                $parts[AccountCode::VatPayable->value] += $vat;
                $parts[AccountCode::Revenue->value] += $quantity * $line->unit_price - $vat;
                $parts[AccountCode::DepositLiability->value] += $quantity * $line->deposit;
                $refundedItems[] = ['line' => $lineNumber, 'quantity' => $quantity, 'amount' => $quantity * ($line->unit_price + $line->deposit)];
            }
            $amount = array_sum($parts);

            $everything = $requested === null;
            if ($everything && $legacyAmountRefunds) {
                $parts = $this->remainder($locked);
                $amount = $locked->refundable();
            }
            if ($amount <= 0 || $amount > $locked->refundable()) {
                throw new DomainRuleViolation('refund_exceeds_sale', "Er kan nog maximaal {$locked->refundable()} cent van deze verkoop teruggestort worden.", 422);
            }

            $refund = new Refund([
                'wallet_id' => $wallet->id,
                'type' => RefundType::Sale,
                'sale_id' => $locked->id,
                'items' => $refundedItems,
                'amount' => $amount,
                'currency' => $locked->currency,
                'status' => RefundStatus::Succeeded,
                'reason' => $void ? 'Geannuleerd aan de kassa'.($reason ? ': '.Str::limit($reason, 120, '') : '') : ($reason !== null ? Str::limit($reason, 160, '') : null),
                'idempotency_key' => $idempotencyKey,
                'requested_by_type' => 'user',
                'requested_by_uuid' => $user->uuid,
                'completed_at' => now(),
            ]);
            $refund->uuid = $refund->newUniqueId();
            $refund->request_uuid = $refund->uuid;

            if ($amount === $locked->amount) {
                /** @var JournalEntry $original */
                $original = JournalEntry::query()->whereKey($locked->journal_entry_id)->firstOrFail();
                $entry = $this->ledger->reverse($original, 'refund', $refund->uuid, ($void ? 'Verkoop geannuleerd' : 'Verkoop terugbetaald')." #{$locked->number}", 'user', $user->uuid);
            } else {
                /** @var Event $event */
                $event = Event::query()->findOrFail($locked->event_id);
                $draft = (new JournalEntryDraft($event, 'sale_refund', 'refund', $refund->uuid, "Verkoop #{$locked->number} gedeeltelijk terugbetaald"))
                    ->credit(AccountCode::WalletCredit, $amount, $wallet)
                    ->by('user', $user->uuid);
                foreach ($parts as $code => $part) {
                    if ($part > 0) {
                        $draft->debit(AccountCode::from((string) $code), $part);
                    }
                }
                $entry = $this->ledger->post($draft);
            }

            $refund->journal_entry_id = $entry->id;
            $refund->save();

            foreach ($take as $lineNumber => $quantity) {
                $line = $lines[$lineNumber - 1];
                $line->forceFill(['refunded_quantity' => $line->refunded_quantity + $quantity])->save();
            }
            $refunded = $locked->refunded_amount + $amount;
            $locked->forceFill([
                'refunded_amount' => $refunded,
                'status' => $void ? SaleStatus::Cancelled : ($refunded === $locked->amount ? SaleStatus::Refunded : SaleStatus::PartiallyRefunded),
            ])->save();

            return ['refund' => $refund, 'created' => true];
        }, 3);

        if ($result['created']) {
            $this->audit->record($void ? 'sale.voided' : 'sale.refunded', $sale, [
                'amount' => $result['refund']->amount, 'refund' => $result['refund']->uuid, 'items' => $result['refund']->items, 'reason' => $reason,
            ], null, $user);
        }

        return $result;
    }

    /**
     * @param  list<array{line: int, quantity: int}>  $items
     * @return array<int, int> line => quantity, merged and sorted
     */
    private static function normalize(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[(int) $item['line']] = ($out[(int) $item['line']] ?? 0) + (int) $item['quantity'];
        }
        ksort($out);

        return $out;
    }

    /**
     * What is left per account after earlier refunds (only for sales migrated with
     * amount-based refunds).
     *
     * @return array<string, int>
     */
    private function remainder(Sale $sale): array
    {
        $taken = LedgerPosting::query()
            ->join('ledger_accounts as a', 'a.id', '=', 'ledger_postings.ledger_account_id')
            ->whereIn('ledger_postings.journal_entry_id', Refund::query()->where('sale_id', $sale->id)->select('journal_entry_id'))
            ->where('ledger_postings.direction', 'D')
            ->groupBy('a.code')
            ->selectRaw('a.code, SUM(ledger_postings.amount) AS taken')
            ->pluck('taken', 'code');

        return [
            AccountCode::Revenue->value => $sale->amount - $sale->vat_amount - $sale->deposit_amount - (int) ($taken[AccountCode::Revenue->value] ?? 0),
            AccountCode::VatPayable->value => $sale->vat_amount - (int) ($taken[AccountCode::VatPayable->value] ?? 0),
            AccountCode::DepositLiability->value => $sale->deposit_amount - (int) ($taken[AccountCode::DepositLiability->value] ?? 0),
        ];
    }
}
