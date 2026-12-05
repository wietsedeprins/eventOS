<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Data;

use EventOS\Modules\Payments\Enums\PaymentIntentStatus;

/** A payment as the provider sees it. */
final readonly class ProviderPayment
{
    /** @param  array{brand?: string, last4?: string}|null  $paymentMethod */
    public function __construct(
        public string $reference,
        public PaymentIntentStatus $status,
        public int $amount,
        public string $currency,
        public ?string $checkoutUrl = null,
        public ?array $paymentMethod = null,
        public ?string $failureCode = null,
    ) {}
}
