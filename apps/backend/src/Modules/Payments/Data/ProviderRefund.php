<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Data;

use EventOS\Modules\Payments\Enums\RefundStatus;

final readonly class ProviderRefund
{
    public function __construct(
        public string $reference,
        public RefundStatus $status,
        public int $amount,
        public ?string $failureCode = null,
    ) {}
}
