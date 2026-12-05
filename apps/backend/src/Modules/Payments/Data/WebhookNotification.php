<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Data;

/**
 * A verified provider notification. Exactly one of $payment / $refund is set for the
 * event types EventOS acts on; others are stored and ignored.
 */
final readonly class WebhookNotification
{
    /** @param  array<string, mixed>  $payload  sanitized payload, safe to store */
    public function __construct(
        public string $eventId,
        public string $type,
        public array $payload,
        public ?ProviderPayment $payment = null,
        public ?ProviderRefund $refund = null,
    ) {}
}
