<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Contracts;

use EventOS\Modules\Payments\Data\PaymentRequest;
use EventOS\Modules\Payments\Data\ProviderPayment;
use EventOS\Modules\Payments\Data\ProviderRefund;
use EventOS\Modules\Payments\Data\RefundRequest;
use EventOS\Modules\Payments\Data\WebhookNotification;
use EventOS\Modules\Payments\Exceptions\InvalidWebhookSignature;
use EventOS\Modules\Payments\Exceptions\PaymentProviderUnavailable;

/**
 * A payment service provider (PSP). Implementations are swappable through
 * config('eventos.payments'); the rest of EventOS only talks to this interface.
 *
 * Rules for every implementation:
 *  - Amounts are integer cents.
 *  - Never return or accept full card data: the visitor pays on the provider's hosted page,
 *    EventOS only ever sees a reference and, at most, the card brand and last four digits.
 *  - createPayment() and refund() are idempotent on the request's idempotency key.
 */
interface PaymentProvider
{
    /** Short, stable name stored with every payment (e.g. "sandbox"). */
    public function key(): string;

    /** @throws PaymentProviderUnavailable */
    public function createPayment(PaymentRequest $request): ProviderPayment;

    /** Current status at the provider (used when polling and to double-check). @throws PaymentProviderUnavailable */
    public function getPayment(string $reference): ProviderPayment;

    /**
     * Verify the signature of a webhook delivery and parse it.
     *
     * @param  array<string, string>  $headers  lower-cased header names
     *
     * @throws InvalidWebhookSignature
     */
    public function parseWebhook(string $payload, array $headers): WebhookNotification;

    /** @throws PaymentProviderUnavailable */
    public function refund(RefundRequest $request): ProviderRefund;
}
