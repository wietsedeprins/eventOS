<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Providers;

use EventOS\Modules\Payments\Contracts\PaymentProvider;
use EventOS\Modules\Payments\Data\PaymentRequest;
use EventOS\Modules\Payments\Data\ProviderPayment;
use EventOS\Modules\Payments\Data\ProviderRefund;
use EventOS\Modules\Payments\Data\RefundRequest;
use EventOS\Modules\Payments\Data\WebhookNotification;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Exceptions\InvalidWebhookSignature;
use EventOS\Modules\Payments\PayloadSanitizer;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

/**
 * Test provider for development, demos and automated tests. No real money moves.
 *
 * - Payments are paid, failed or cancelled on a local checkout page (/sandbox/checkout/{ref})
 *   or with simulate() in tests; each outcome produces a signed webhook like a real PSP.
 * - Webhooks are signed: header `Sandbox-Signature: t=<unix>,v1=<hex hmac-sha256(secret, "t.body")>`,
 *   accepted within a tolerance window (replay protection).
 * - Refunds of an amount ending in 13 cents are declined (to test failed refunds).
 */
final class SandboxPaymentProvider implements PaymentProvider
{
    public const KEY = 'sandbox';

    public const SIGNATURE_HEADER = 'sandbox-signature';

    private const TTL = 86400;

    public function __construct(
        private readonly Cache $cache,
        private readonly string $webhookSecret,
        private readonly int $toleranceSeconds = 300,
    ) {
        if (strlen($webhookSecret) < 16) {
            throw new InvalidArgumentException('The sandbox webhook secret must be at least 16 characters.');
        }
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function createPayment(PaymentRequest $request): ProviderPayment
    {
        // Idempotent: the same key always returns the same payment.
        $reference = $this->cache->get('sbx:key:'.$request->idempotencyKey);
        if (is_string($reference) && ($state = $this->state($reference)) !== null) {
            return $this->toPayment($state);
        }

        $reference = 'sbx_pay_'.Str::lower(Str::random(20));
        $state = [
            'reference' => $reference,
            'status' => PaymentIntentStatus::Pending->value,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'description' => $request->description,
            'return_url' => $request->returnUrl,
            'metadata' => $request->metadata,
            'refunded' => 0,
            'refunds' => [],
            'payment_method' => null,
            'expires_at' => now()->addMinutes(30)->getTimestamp(),
        ];
        $this->save($state);
        $this->cache->put('sbx:key:'.$request->idempotencyKey, $reference, self::TTL);

        return $this->toPayment($state);
    }

    public function getPayment(string $reference): ProviderPayment
    {
        $state = $this->state($reference) ?? throw new InvalidArgumentException("Unknown sandbox payment {$reference}.");

        if ($state['status'] === PaymentIntentStatus::Pending->value && $state['expires_at'] < now()->getTimestamp()) {
            $state['status'] = PaymentIntentStatus::Expired->value;
            $this->save($state);
        }

        return $this->toPayment($state);
    }

    public function parseWebhook(string $payload, array $headers): WebhookNotification
    {
        $this->verifySignature($payload, $headers[self::SIGNATURE_HEADER] ?? '');

        try {
            $data = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidWebhookSignature('Malformed payload.');
        }
        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['type'] ?? null) || ! is_array($data['data'] ?? null)) {
            throw new InvalidWebhookSignature('Malformed payload.');
        }

        $object = $data['data'];
        $payment = null;
        $refund = null;
        if (str_starts_with($data['type'], 'payment.')) {
            $payment = new ProviderPayment(
                reference: (string) ($object['reference'] ?? ''),
                status: PaymentIntentStatus::tryFrom((string) ($object['status'] ?? '')) ?? PaymentIntentStatus::Pending,
                amount: (int) ($object['amount'] ?? 0),
                currency: (string) ($object['currency'] ?? ''),
                paymentMethod: PayloadSanitizer::paymentMethod(is_array($object['payment_method'] ?? null) ? $object['payment_method'] : null),
                failureCode: isset($object['failure_code']) ? (string) $object['failure_code'] : null,
            );
        } elseif (str_starts_with($data['type'], 'refund.')) {
            $refund = new ProviderRefund(
                reference: (string) ($object['reference'] ?? ''),
                status: RefundStatus::tryFrom((string) ($object['status'] ?? '')) ?? RefundStatus::Pending,
                amount: (int) ($object['amount'] ?? 0),
                failureCode: isset($object['failure_code']) ? (string) $object['failure_code'] : null,
            );
        }

        return new WebhookNotification($data['id'], $data['type'], PayloadSanitizer::clean($data), $payment, $refund);
    }

    public function refund(RefundRequest $request): ProviderRefund
    {
        $state = $this->state($request->paymentReference) ?? throw new InvalidArgumentException('Unknown sandbox payment.');

        if (isset($state['refunds'][$request->idempotencyKey])) {
            $r = $state['refunds'][$request->idempotencyKey];

            return new ProviderRefund($r['reference'], RefundStatus::from($r['status']), $r['amount'], $r['failure_code']);
        }

        $failure = match (true) {
            $state['status'] !== PaymentIntentStatus::Succeeded->value => 'payment_not_paid',
            $state['amount'] < $state['refunded'] + $request->amount => 'amount_exceeds_payment',
            $request->amount % 100 === 13 => 'sandbox_refund_declined',
            default => null,
        };

        $r = [
            'reference' => 'sbx_re_'.Str::lower(Str::random(20)),
            'status' => $failure === null ? RefundStatus::Succeeded->value : RefundStatus::Failed->value,
            'amount' => $request->amount,
            'failure_code' => $failure,
        ];
        if ($failure === null) {
            $state['refunded'] += $request->amount;
        }
        $state['refunds'][$request->idempotencyKey] = $r;
        $this->save($state);

        return new ProviderRefund($r['reference'], RefundStatus::from($r['status']), $r['amount'], $failure);
    }

    /**
     * Sandbox only: let the "visitor" finish the payment and build the webhook the provider
     * would send. Outcomes: succeeded | failed | cancelled | expired.
     *
     * @return array{payload: string, headers: array<string, string>}
     */
    public function simulate(string $reference, PaymentIntentStatus $outcome): array
    {
        $state = $this->state($reference) ?? throw new InvalidArgumentException('Unknown sandbox payment.');
        if (! $outcome->isFinal()) {
            throw new InvalidArgumentException('Simulate a final outcome.');
        }

        if ($state['status'] === PaymentIntentStatus::Pending->value) {
            $state['status'] = $outcome->value;
            $state['payment_method'] = $outcome === PaymentIntentStatus::Succeeded ? ['brand' => 'visa', 'last4' => '4242'] : null;
            $state['failure_code'] = $outcome === PaymentIntentStatus::Failed ? 'card_declined' : null;
            $this->save($state);
        }

        return $this->webhookFor($state);
    }

    /** The webhook for the payment's current state (a real PSP may resend it any time). @return array{payload: string, headers: array<string, string>} */
    public function webhookFor(array|string $state): array
    {
        $state = is_string($state) ? ($this->state($state) ?? throw new InvalidArgumentException('Unknown sandbox payment.')) : $state;

        return $this->signedEvent('payment.'.$state['status'], [
            'reference' => $state['reference'],
            'status' => $state['status'],
            'amount' => $state['amount'],
            'currency' => $state['currency'],
            'metadata' => $state['metadata'],
            'payment_method' => $state['payment_method'],
            'failure_code' => $state['failure_code'] ?? null,
        ], 'sbx_evt_'.hash('xxh128', $state['reference'].':'.$state['status']));
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array{payload: string, headers: array<string, string>}
     */
    public function signedEvent(string $type, array $object, ?string $eventId = null, ?int $timestamp = null): array
    {
        $payload = json_encode([
            'id' => $eventId ?? 'sbx_evt_'.Str::lower(Str::random(24)),
            'type' => $type,
            'created' => $timestamp ?? now()->getTimestamp(),
            'data' => $object,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return ['payload' => $payload, 'headers' => [self::SIGNATURE_HEADER => $this->sign($payload, $timestamp)]];
    }

    public function sign(string $payload, ?int $timestamp = null): string
    {
        $t = $timestamp ?? now()->getTimestamp();

        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, $this->webhookSecret);
    }

    /** @return array<string, mixed>|null */
    public function state(string $reference): ?array
    {
        $state = $this->cache->get('sbx:pay:'.$reference);

        return is_array($state) ? $state : null;
    }

    private function verifySignature(string $payload, string $header): void
    {
        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$k] = $v;
        }
        if (! isset($parts['t'], $parts['v1']) || ! ctype_digit($parts['t'])) {
            throw new InvalidWebhookSignature('Missing signature.');
        }
        if (abs(now()->getTimestamp() - (int) $parts['t']) > $this->toleranceSeconds) {
            throw new InvalidWebhookSignature('Signature timestamp outside the tolerance window.');
        }
        $expected = hash_hmac('sha256', $parts['t'].'.'.$payload, $this->webhookSecret);
        if (! hash_equals($expected, $parts['v1'])) {
            throw new InvalidWebhookSignature('Signature mismatch.');
        }
    }

    /** @param  array<string, mixed>  $state */
    private function save(array $state): void
    {
        $this->cache->put('sbx:pay:'.$state['reference'], $state, self::TTL);
    }

    /** @param  array<string, mixed>  $state */
    private function toPayment(array $state): ProviderPayment
    {
        return new ProviderPayment(
            reference: $state['reference'],
            status: PaymentIntentStatus::from($state['status']),
            amount: $state['amount'],
            currency: $state['currency'],
            checkoutUrl: $state['status'] === PaymentIntentStatus::Pending->value ? route('sandbox.checkout.show', $state['reference']) : null,
            paymentMethod: $state['payment_method'],
            failureCode: $state['failure_code'] ?? null,
        );
    }
}
