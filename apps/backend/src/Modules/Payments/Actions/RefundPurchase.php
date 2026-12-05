<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Ledger\Models\LedgerPosting;
use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Enums\RefundType;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Wallet\Actions\RecordPurchase;
use EventOS\Modules\Wallet\Models\Purchase;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cancels a sale (fully or partly): the amount returns to the wallet.
 *
 *  - Full refund of an untouched sale: a counter-entry of the sale entry (LedgerService::reverse).
 *  - Partial refund: D 4000 / D 2400 / D 2200 in proportion to the sale, C 2100.W. The last
 *    refund takes exactly what is left per account, so rounding never leaves a cent behind.
 *
 * Allowed on a blocked wallet (it is a correction, the credit stays frozen in the wallet).
 * Under a row lock on the purchase; idempotent on the Idempotency-Key.
 */
final class RefundPurchase
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{refund: Refund, created: bool} */
    public function __invoke(Purchase $purchase, ?int $amount, string $idempotencyKey, User $user, ?string $reason = null): array
    {
        $result = DB::transaction(function () use ($purchase, $amount, $idempotencyKey, $user, $reason): array {
            /** @var Wallet $wallet */
            $wallet = Wallet::query()->with('event')->whereKey($purchase->wallet_id)->lockForUpdate()->firstOrFail();
            /** @var Purchase $locked */
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            $existing = Refund::query()->where('wallet_id', $wallet->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ($existing->purchase_id !== $locked->id || ($amount !== null && $existing->amount !== $amount)) {
                    throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een andere terugbetaling.', 422);
                }

                return ['refund' => $existing, 'created' => false];
            }

            $refundable = $locked->amount - $locked->refunded_amount;
            $amount ??= $refundable;
            if ($amount <= 0 || $amount > $refundable) {
                throw new DomainRuleViolation('refund_exceeds_purchase', "Er kan nog maximaal {$refundable} cent van deze aankoop teruggestort worden.", 422);
            }

            $refund = new Refund([
                'wallet_id' => $wallet->id,
                'type' => RefundType::Purchase,
                'purchase_id' => $locked->id,
                'amount' => $amount,
                'currency' => $locked->currency,
                'status' => RefundStatus::Succeeded,
                'reason' => $reason !== null ? Str::limit($reason, 160, '') : null,
                'idempotency_key' => $idempotencyKey,
                'requested_by_type' => 'user',
                'requested_by_uuid' => $user->uuid,
                'completed_at' => now(),
            ]);
            $refund->uuid = $refund->newUniqueId();
            $refund->request_uuid = $refund->uuid;

            /** @var JournalEntry $sale */
            $sale = JournalEntry::query()->whereKey($locked->journal_entry_id)->firstOrFail();
            $entry = $amount === $locked->amount
                ? $this->ledger->reverse($sale, 'refund', $refund->uuid, 'Aankoop geannuleerd'.($reason ? ': '.Str::limit($reason, 80, '') : ''), 'user', $user->uuid)
                : $this->ledger->post($this->partial($locked, $wallet, $amount, $refund->uuid, $user));

            $refund->journal_entry_id = $entry->id;
            $refund->save();

            $refunded = $locked->refunded_amount + $amount;
            $locked->forceFill([
                'refunded_amount' => $refunded,
                'status' => $refunded === $locked->amount ? Purchase::REFUNDED : Purchase::PARTIALLY_REFUNDED,
            ])->save();

            return ['refund' => $refund, 'created' => true];
        }, 3);

        if ($result['created']) {
            $this->audit->record('purchase.refunded', $purchase, ['amount' => $result['refund']->amount, 'refund' => $result['refund']->uuid, 'reason' => $reason], null, $user);
        }

        return $result;
    }

    private function partial(Purchase $purchase, Wallet $wallet, int $amount, string $refundUuid, User $user): JournalEntryDraft
    {
        $original = [
            AccountCode::Revenue->value => $purchase->amount - $purchase->vat_amount - $purchase->deposit_amount,
            AccountCode::VatPayable->value => $purchase->vat_amount,
            AccountCode::DepositLiability->value => $purchase->deposit_amount,
        ];

        // What earlier refunds of this purchase already took per account.
        $taken = LedgerPosting::query()
            ->join('ledger_accounts as a', 'a.id', '=', 'ledger_postings.ledger_account_id')
            ->whereIn('ledger_postings.journal_entry_id', Refund::query()->where('purchase_id', $purchase->id)->select('journal_entry_id'))
            ->where('ledger_postings.direction', 'D')
            ->groupBy('a.code')
            ->selectRaw('a.code, SUM(ledger_postings.amount) AS taken')
            ->pluck('taken', 'code');

        $parts = [];
        if ($amount === $purchase->amount - $purchase->refunded_amount) {
            foreach ($original as $code => $total) {
                $parts[$code] = $total - (int) ($taken[$code] ?? 0);
            }
        } else {
            $vat = RecordPurchase::roundHalfEven($amount * $original[AccountCode::VatPayable->value], $purchase->amount);
            $deposit = RecordPurchase::roundHalfEven($amount * $original[AccountCode::DepositLiability->value], $purchase->amount);
            $parts = [
                AccountCode::VatPayable->value => min($vat, $original[AccountCode::VatPayable->value] - (int) ($taken[AccountCode::VatPayable->value] ?? 0)),
                AccountCode::DepositLiability->value => min($deposit, $original[AccountCode::DepositLiability->value] - (int) ($taken[AccountCode::DepositLiability->value] ?? 0)),
            ];
            $parts[AccountCode::Revenue->value] = $amount - $parts[AccountCode::VatPayable->value] - $parts[AccountCode::DepositLiability->value];
        }

        $draft = (new JournalEntryDraft($wallet->event, 'sale_refund', 'refund', $refundUuid, 'Aankoop gedeeltelijk teruggestort'))
            ->credit(AccountCode::WalletCredit, $amount, $wallet)
            ->by('user', $user->uuid);
        foreach ($parts as $code => $part) {
            if ($part > 0) {
                $draft->debit(AccountCode::from((string) $code), $part);
            }
        }

        return $draft;
    }
}
