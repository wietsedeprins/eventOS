<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Payments\Data\PaymentRequest;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Wallet\Enums\TopupStatus;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Online top-up: creates the top-up and its payment intent, then registers the payment at
 * the provider and returns the checkout URL. Nothing is booked yet: the wallet is credited
 * only when the provider confirms the payment (ApplyPaymentUpdate).
 *
 * Double payment requests are impossible:
 *  - the client's Idempotency-Key is unique per wallet (same key → same top-up);
 *  - one payment intent per top-up (unique topup_id);
 *  - the intent is registered at the provider under a row lock and with the intent's uuid
 *    as the provider's idempotency key, so concurrent retries create one provider payment.
 */
final class StartTopupPayment
{
    public function __construct(
        private readonly PaymentProviderManager $providers,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{topup: Topup, intent: PaymentIntent, created: bool} */
    public function __invoke(Visitor $visitor, Wallet $wallet, int $amount, string $idempotencyKey, ?string $returnUrl = null): array
    {
        $topup = $this->find($wallet, $idempotencyKey);
        $created = false;

        if ($topup !== null) {
            $this->assertSameRequest($topup, $amount);
        } else {
            $this->assertCanTopUp($wallet);
            try {
                $topup = DB::transaction(fn (): Topup => $this->create($wallet, $amount, $idempotencyKey));
                $created = true;
            } catch (UniqueConstraintViolationException) {
                $topup = $this->find($wallet, $idempotencyKey) ?? throw new LogicException('Top-up vanished.');
                $this->assertSameRequest($topup, $amount);
            }
        }

        $intent = PaymentIntent::query()->where('topup_id', $topup->id)->first();
        if ($intent === null) {
            throw new DomainRuleViolation('topup_without_payment', 'Deze opwaardering kan niet (meer) betaald worden.');
        }

        $intent = $this->register($intent, $wallet, $returnUrl);

        if ($created) {
            $this->audit->record('topup.started', $topup, ['wallet' => $wallet->uuid, 'amount' => $amount, 'provider' => $intent->provider], null, $visitor);
        }

        return ['topup' => $topup->refresh(), 'intent' => $intent, 'created' => $created];
    }

    private function create(Wallet $wallet, int $amount, string $idempotencyKey): Topup
    {
        $provider = $this->providers->default()->key();
        $ttl = (int) config('eventos.payments.intent_ttl_minutes', 30);

        $topup = Topup::query()->create([
            'wallet_id' => $wallet->id,
            'channel' => 'online',
            'amount' => $amount,
            'currency' => $wallet->currency,
            'status' => TopupStatus::Pending,
            'idempotency_key' => $idempotencyKey,
            'provider' => $provider,
            'expires_at' => now()->addMinutes($ttl),
        ]);

        PaymentIntent::query()->create([
            'wallet_id' => $wallet->id,
            'topup_id' => $topup->id,
            'provider' => $provider,
            'amount' => $amount,
            'currency' => $wallet->currency,
            'status' => PaymentIntentStatus::Created,
            'expires_at' => $topup->expires_at,
        ]);

        return $topup;
    }

    /** Register the intent at the provider exactly once (row lock + provider idempotency). */
    private function register(PaymentIntent $intent, Wallet $wallet, ?string $returnUrl): PaymentIntent
    {
        if ($intent->status !== PaymentIntentStatus::Created) {
            return $intent;
        }

        return DB::transaction(function () use ($intent, $wallet, $returnUrl): PaymentIntent {
            /** @var PaymentIntent $locked */
            $locked = PaymentIntent::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PaymentIntentStatus::Created) {
                return $locked; // a concurrent request registered it meanwhile
            }

            $payment = $this->providers->provider($locked->provider)->createPayment(new PaymentRequest(
                idempotencyKey: $locked->uuid,
                amount: $locked->amount,
                currency: $locked->currency,
                description: 'Opwaardering wallet '.$wallet->event->name,
                returnUrl: $returnUrl,
                metadata: ['payment_intent' => $locked->uuid, 'wallet' => $wallet->uuid],
            ));

            $locked->forceFill([
                'provider_reference' => $payment->reference,
                'checkout_url' => $payment->checkoutUrl,
                'status' => PaymentIntentStatus::Pending,
            ])->save();

            return $locked;
        });
    }

    private function assertCanTopUp(Wallet $wallet): void
    {
        if (! $wallet->isActive()) {
            throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
        }
        if (! in_array($wallet->event->status, [EventStatus::Published, EventStatus::Live], true)) {
            throw new DomainRuleViolation('event_not_open', 'Opwaarderen kan niet (meer) voor dit evenement.');
        }
    }

    private function find(Wallet $wallet, string $key): ?Topup
    {
        return Topup::query()->where('wallet_id', $wallet->id)->where('idempotency_key', $key)->first();
    }

    private function assertSameRequest(Topup $topup, int $amount): void
    {
        if ($topup->amount !== $amount) {
            throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een ander bedrag.', 422);
        }
    }
}
