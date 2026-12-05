<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\InsufficientFunds;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Payments\Data\ProviderRefund;
use EventOS\Modules\Payments\Data\RefundRequest;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Enums\RefundType;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pays wallet credit back to the visitor through the payment provider.
 *
 * 1. Under a row lock on the wallet (and on the payment intents used): the amount is
 *    allocated over the wallet's online payments (newest first, never more than was paid
 *    with each) and reserved in the ledger: D 2100.W / C 2300 per payment. The credit can
 *    no longer be spent from that moment.
 * 2. After commit, each part is refunded at the provider (idempotency key = refund uuid)
 *    and settled by SettleRefund (paid out, or counter-booked back to the wallet).
 *
 * Idempotent on the Idempotency-Key: a retry returns the same refund request.
 */
final class RequestWalletRefund
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly PaymentProviderManager $providers,
        private readonly SettleRefund $settle,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  int|null  $amount  null = all available credit
     * @return Collection<int, Refund>
     */
    public function __invoke(Wallet $wallet, ?int $amount, string $idempotencyKey, User|Visitor $requester, ?string $reason = null): Collection
    {
        [$refunds, $created] = DB::transaction(function () use ($wallet, $amount, $idempotencyKey, $requester, $reason): array {
            /** @var Wallet $locked */
            $locked = Wallet::query()->with('event')->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $existing = Refund::query()->where('wallet_id', $locked->id)->where('idempotency_key', $idempotencyKey)->orderBy('id')->get();
            if ($existing->isNotEmpty()) {
                if ($amount !== null && $existing->sum('amount') !== $amount) {
                    throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een ander bedrag.', 422);
                }

                return [$existing, false];
            }

            if (! $locked->isActive()) {
                throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
            }

            $available = (int) WalletAccount::query()->where('wallet_id', $locked->id)->where('type', WalletAccount::AVAILABLE)->value('balance');
            $amount ??= $available;
            if ($amount <= 0) {
                throw new DomainRuleViolation('nothing_to_refund', 'Er is geen saldo om terug te betalen.');
            }
            if ($amount > $available) {
                throw new InsufficientFunds;
            }

            /** @var Collection<int, PaymentIntent> $intents */
            $intents = PaymentIntent::query()
                ->where('wallet_id', $locked->id)
                ->where('status', PaymentIntentStatus::Succeeded->value)
                ->whereColumn('refunded_amount', '<', 'amount')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            if ($intents->sum(fn (PaymentIntent $i) => $i->refundable()) < $amount) {
                throw new DomainRuleViolation('refund_exceeds_online_payments', 'Dit bedrag is hoger dan wat online betaald werd. Contant opgewaardeerd saldo wordt aan de infobalie terugbetaald.');
            }

            $requestUuid = (string) Str::uuid7();
            $remaining = $amount;
            $refunds = new Collection;
            foreach ($intents as $intent) {
                if ($remaining === 0) {
                    break;
                }
                $part = min($remaining, $intent->refundable());
                $remaining -= $part;

                $refund = new Refund([
                    'wallet_id' => $locked->id,
                    'type' => RefundType::Payout,
                    'payment_intent_id' => $intent->id,
                    'request_uuid' => $requestUuid,
                    'amount' => $part,
                    'currency' => $locked->currency,
                    'status' => RefundStatus::Pending,
                    'reason' => $reason !== null ? Str::limit($reason, 160, '') : null,
                    'provider' => $intent->provider,
                    'idempotency_key' => $idempotencyKey,
                    'requested_by_type' => $requester instanceof User ? 'user' : 'visitor',
                    'requested_by_uuid' => $requester->uuid,
                ]);
                $refund->uuid = $refund->newUniqueId();

                $entry = $this->ledger->post(
                    (new JournalEntryDraft($locked->event, 'refund_reserved', 'refund', $refund->uuid, 'Terugbetaling aangevraagd'))
                        ->debit(AccountCode::WalletCredit, $part, $locked)
                        ->credit(AccountCode::RefundsPayable, $part)
                        ->by($refund->requested_by_type, $requester->uuid)
                );
                $refund->journal_entry_id = $entry->id;
                $refund->save();

                $intent->forceFill(['refunded_amount' => $intent->refunded_amount + $part])->save();
                $refunds->push($refund);
            }

            return [$refunds, true];
        }, 3);

        if ($created) {
            $this->audit->record('refund.requested', $wallet, [
                'request' => $refunds->first()?->request_uuid, 'amount' => $refunds->sum('amount'), 'parts' => $refunds->count(), 'reason' => $reason,
            ], null, $requester);
        }

        // Outside the transaction: call the provider for every part that is still open.
        foreach ($refunds as $refund) {
            if ($refund->status === RefundStatus::Pending && $refund->provider_reference === null) {
                $this->execute($refund);
            }
        }

        return Refund::query()->whereIn('id', $refunds->pluck('id'))->orderBy('id')->get();
    }

    /** Ask the provider to pay out one part. Unreachable provider: stays pending (retried by eventos:refunds:retry). */
    public function execute(Refund $refund): void
    {
        $refund->loadMissing('paymentIntent');
        try {
            $result = $this->providers->provider((string) $refund->provider)->refund(new RefundRequest(
                idempotencyKey: $refund->uuid,
                paymentReference: (string) $refund->paymentIntent?->provider_reference,
                amount: $refund->amount,
                currency: $refund->currency,
                reason: $refund->reason,
            ));
        } catch (Throwable $e) {
            report($e);

            return;
        }

        ($this->settle)($refund, new ProviderRefund($result->reference, $result->status, $result->amount, $result->failureCode), 'api');
    }
}
