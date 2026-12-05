<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Data;

final readonly class RefundRequest
{
    public function __construct(
        public string $idempotencyKey,
        public string $paymentReference,
        public int $amount,
        public string $currency,
        public ?string $reason = null,
    ) {}
}
