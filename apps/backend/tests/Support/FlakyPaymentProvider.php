<?php

namespace Tests\Support;

use EventOS\Modules\Payments\Contracts\PaymentProvider;
use EventOS\Modules\Payments\Data\PaymentRequest;
use EventOS\Modules\Payments\Data\ProviderPayment;
use EventOS\Modules\Payments\Data\ProviderRefund;
use EventOS\Modules\Payments\Data\RefundRequest;
use EventOS\Modules\Payments\Data\WebhookNotification;
use EventOS\Modules\Payments\Exceptions\PaymentProviderUnavailable;

/** Wraps a provider and makes chosen operations fail as if the provider were unreachable. */
final class FlakyPaymentProvider implements PaymentProvider
{
    /** @param  list<string>  $failing  createPayment | getPayment | refund */
    public function __construct(private readonly PaymentProvider $inner, public array $failing) {}

    public function key(): string
    {
        return $this->inner->key();
    }

    public function createPayment(PaymentRequest $request): ProviderPayment
    {
        $this->maybeFail('createPayment');

        return $this->inner->createPayment($request);
    }

    public function getPayment(string $reference): ProviderPayment
    {
        $this->maybeFail('getPayment');

        return $this->inner->getPayment($reference);
    }

    public function parseWebhook(string $payload, array $headers): WebhookNotification
    {
        return $this->inner->parseWebhook($payload, $headers);
    }

    public function refund(RefundRequest $request): ProviderRefund
    {
        $this->maybeFail('refund');

        return $this->inner->refund($request);
    }

    private function maybeFail(string $operation): void
    {
        if (in_array($operation, $this->failing, true)) {
            throw new PaymentProviderUnavailable('timeout');
        }
    }
}
