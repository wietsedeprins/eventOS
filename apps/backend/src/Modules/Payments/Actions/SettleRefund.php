<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Payments\Data\ProviderRefund;
use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Enums\RefundType;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Applies the provider's result for a payout refund (synchronous answer or webhook).
 *
 *  - succeeded: the reserved amount leaves the PSP account: D 2300 / C 1100.
 *  - failed:    counter-entry of the reservation (D 2300 / C 2100.W): the credit returns to
 *               the wallet and the payment intent's refundable amount is restored.
 *  - pending:   only the provider reference is stored.
 *
 * Under a row lock on the refund; a final refund never changes again.
 */
final class SettleRefund
{
    public const APPLIED = 'applied';

    public const UNCHANGED = 'unchanged';

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(Refund $refund, ProviderRefund $result, string $via): string
    {
        if ($refund->type !== RefundType::Payout) {
            throw new LogicException('Only payout refunds are settled by a provider.');
        }

        [$outcome, $audit] = DB::transaction(function () use ($refund, $result, $via): array {
            /** @var Refund $locked */
            $locked = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== RefundStatus::Pending) {
                return [self::UNCHANGED, null];
            }
            if ($locked->provider_reference !== null && $result->reference !== $locked->provider_reference) {
                return [self::UNCHANGED, null];
            }

            $locked->provider_reference = $result->reference;
            if ($result->status === RefundStatus::Pending) {
                $locked->save();

                return [self::UNCHANGED, null];
            }

            /** @var Wallet $wallet */
            $wallet = Wallet::query()->with('event')->whereKey($locked->wallet_id)->firstOrFail();

            if ($result->status === RefundStatus::Succeeded) {
                $entry = $this->ledger->post(
                    (new JournalEntryDraft($wallet->event, 'refund_paid', 'refund_settlement', $locked->uuid, 'Terugbetaling uitgevoerd'))
                        ->debit(AccountCode::RefundsPayable, $locked->amount)
                        ->credit(AccountCode::PspClearing, $locked->amount)
                        ->by('provider')
                );
            } else {
                /** @var JournalEntry $reservation */
                $reservation = JournalEntry::query()->whereKey($locked->journal_entry_id)->firstOrFail();
                $entry = $this->ledger->reverse($reservation, 'refund_settlement', $locked->uuid, 'Terugbetaling mislukt: '.($result->failureCode ?? 'onbekend'), 'provider');

                PaymentIntent::query()->whereKey($locked->payment_intent_id)->lockForUpdate()->firstOrFail();
                PaymentIntent::query()->whereKey($locked->payment_intent_id)->decrement('refunded_amount', $locked->amount);
            }

            $locked->forceFill([
                'status' => $result->status,
                'failure_code' => $result->failureCode,
                'settlement_journal_entry_id' => $entry->id,
                'completed_at' => now(),
            ])->save();

            return [self::APPLIED, ['refund.'.$result->status->value, $locked, [
                'amount' => $locked->amount, 'via' => $via, 'failure_code' => $result->failureCode, 'journal_entry' => $entry->uuid,
            ]]];
        }, 3);

        if ($audit !== null) {
            $this->audit->record($audit[0], $audit[1], $audit[2]);
        }

        return $outcome;
    }
}
