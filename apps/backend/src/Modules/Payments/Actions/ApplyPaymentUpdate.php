<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Payments\Data\ProviderPayment;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\PayloadSanitizer;
use EventOS\Modules\Wallet\Enums\TopupStatus;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Applies a status reported by the provider (webhook or polling) to a payment intent.
 *
 * Runs under a row lock on the intent, so the same update arriving twice (or a webhook and a
 * poll at the same time) is applied once. A successful payment books D 1100 / C 2100.W with
 * the intent as source: the ledger's source idempotency makes a double credit impossible
 * even if this code were reached twice.
 *
 * Inconsistent reports are never "fixed" silently: a success after we recorded a failure, or
 * an amount/currency that does not match, marks the intent `requires_review` and books
 * nothing; reconciliation lists it.
 */
final class ApplyPaymentUpdate
{
    public const APPLIED = 'applied';

    public const UNCHANGED = 'unchanged';

    public const REVIEW = 'review';

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(PaymentIntent $intent, ProviderPayment $update, string $via): string
    {
        if ($intent->organization_id !== $this->tenant->id()) {
            throw new LogicException('Payment intent outside the current tenant.');
        }

        [$outcome, $audit] = DB::transaction(function () use ($intent, $update, $via): array {
            /** @var PaymentIntent $locked */
            $locked = PaymentIntent::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();

            // An intent never registered at the provider can only be closed (expiry), never paid.
            $unregistered = $locked->provider_reference === null && $update->status !== PaymentIntentStatus::Succeeded;
            if (! $unregistered && $update->reference !== $locked->provider_reference) {
                return $this->review($locked, 'reference_mismatch', $update, $via);
            }
            if ($update->status === $locked->status) {
                return [self::UNCHANGED, null];
            }
            if (! $locked->status->canTransitionTo($update->status)) {
                // Money taken after we closed the intent as failed/cancelled/expired.
                if ($update->status === PaymentIntentStatus::Succeeded) {
                    return $this->review($locked, 'late_success', $update, $via);
                }

                return [self::UNCHANGED, null]; // stale or out-of-order notification
            }
            if ($update->status === PaymentIntentStatus::Succeeded
                && ($update->amount !== $locked->amount || strtoupper($update->currency) !== $locked->currency)) {
                return $this->review($locked, 'amount_mismatch', $update, $via);
            }

            /** @var Topup $topup */
            $topup = Topup::query()->whereKey($locked->topup_id)->firstOrFail();

            if ($update->status === PaymentIntentStatus::Succeeded) {
                /** @var Wallet $wallet */
                $wallet = Wallet::query()->with('event')->whereKey($locked->wallet_id)->firstOrFail();
                // A blocked wallet still receives a payment the visitor already made: the money is theirs.
                $entry = $this->ledger->post(
                    (new JournalEntryDraft($wallet->event, 'topup', 'payment_intent', $locked->uuid, 'Online opwaardering ('.$locked->provider.')'))
                        ->debit(AccountCode::PspClearing, $locked->amount)
                        ->credit(AccountCode::WalletCredit, $locked->amount, $wallet)
                        ->by('provider')
                );

                $locked->forceFill([
                    'status' => PaymentIntentStatus::Succeeded,
                    'succeeded_at' => now(),
                    'payment_method' => PayloadSanitizer::paymentMethod($update->paymentMethod),
                    'checkout_url' => null,
                ])->save();
                $topup->forceFill(['status' => TopupStatus::Succeeded, 'journal_entry_id' => $entry->id])->save();

                return [self::APPLIED, ['topup.succeeded', $topup, ['amount' => $locked->amount, 'via' => $via, 'journal_entry' => $entry->uuid]]];
            }

            $locked->forceFill([
                'status' => $update->status,
                'failure_code' => $update->failureCode,
                'checkout_url' => $update->status->isFinal() ? null : $locked->checkout_url,
            ])->save();
            $topup->forceFill([
                'status' => TopupStatus::from($update->status->value),
                'failure_reason' => $update->failureCode ?? ($update->status->isFinal() ? $update->status->value : null),
            ])->save();

            return [self::APPLIED, $update->status->isFinal()
                ? ['topup.'.$update->status->value, $topup, ['amount' => $locked->amount, 'via' => $via, 'failure_code' => $update->failureCode]]
                : null];
        }, 3);

        if ($audit !== null) {
            $this->audit->record($audit[0], $audit[1], $audit[2]);
        }

        return $outcome;
    }

    /** @return array{0: string, 1: array{0: string, 1: PaymentIntent, 2: array<string, mixed>}} */
    private function review(PaymentIntent $intent, string $reason, ProviderPayment $update, string $via): array
    {
        $intent->forceFill(['requires_review' => true])->save();

        return [self::REVIEW, ['payment.requires_review', $intent, [
            'reason' => $reason, 'via' => $via, 'reported_status' => $update->status->value,
            'reported_amount' => $update->amount, 'reported_currency' => $update->currency,
        ]]];
    }
}
