<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Actions;

use EventOS\Modules\Payments\Data\WebhookNotification;
use EventOS\Modules\Payments\Enums\WebhookStatus;
use EventOS\Modules\Payments\Exceptions\InvalidWebhookSignature;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\PaymentWebhook;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Webhook inbox. Every delivery is verified (signature), stored (sanitized) and processed
 * at most once per provider event id:
 *  - unique (provider, provider_event_id) + a row lock on the inbox row: a duplicate or
 *    concurrent delivery of the same event waits, then sees it was processed → no-op;
 *  - a failed processing attempt is recorded and retried on the provider's next delivery.
 */
final class ProcessPaymentWebhook
{
    public function __construct(
        private readonly PaymentProviderManager $providers,
        private readonly TenantContext $tenant,
        private readonly ApplyPaymentUpdate $applyPayment,
        private readonly SettleRefund $settleRefund,
    ) {}

    /**
     * @param  array<string, string>  $headers  lower-cased
     * @return array{http: int, result: string, webhook: PaymentWebhook|null}
     */
    public function __invoke(string $provider, string $payload, array $headers, ?string $ip = null): array
    {
        if (! $this->providers->has($provider)) {
            return ['http' => 404, 'result' => 'unknown_provider', 'webhook' => null];
        }

        try {
            $notification = $this->providers->provider($provider)->parseWebhook($payload, $headers);
        } catch (InvalidWebhookSignature $e) {
            $webhook = PaymentWebhook::query()->create([
                'uuid' => (string) Str::uuid7(),
                'provider' => $provider,
                'signature_valid' => false,
                'payload' => null, // unverified content is not stored
                'status' => WebhookStatus::Rejected,
                'error' => Str::limit($e->getMessage(), 250, ''),
                'ip' => $ip,
                'received_at' => now(),
            ]);

            return ['http' => 400, 'result' => 'invalid_signature', 'webhook' => $webhook];
        }

        $webhook = $this->record($provider, $notification, $ip);

        try {
            $result = DB::transaction(function () use ($webhook, $notification): string {
                /** @var PaymentWebhook $locked */
                $locked = PaymentWebhook::query()->whereKey($webhook->id)->lockForUpdate()->firstOrFail();
                if (in_array($locked->status, [WebhookStatus::Processed, WebhookStatus::Ignored], true)) {
                    return 'duplicate';
                }

                [$status, $result, $links] = $this->dispatch($notification);
                $locked->forceFill([...$links, 'status' => $status, 'error' => $status === WebhookStatus::Ignored ? $result : null, 'processed_at' => now()])->save();

                return $result;
            }, 3);
        } catch (Throwable $e) {
            PaymentWebhook::query()->whereKey($webhook->id)->update([
                'status' => WebhookStatus::Failed->value,
                'error' => Str::limit(class_basename($e).': '.$e->getMessage(), 250, ''),
            ]);
            report($e);

            return ['http' => 500, 'result' => 'failed', 'webhook' => $webhook->refresh()];
        }

        return ['http' => 200, 'result' => $result, 'webhook' => $webhook->refresh()];
    }

    private function record(string $provider, WebhookNotification $notification, ?string $ip): PaymentWebhook
    {
        try {
            return PaymentWebhook::query()->create([
                'uuid' => (string) Str::uuid7(),
                'provider' => $provider,
                'provider_event_id' => $notification->eventId,
                'event_type' => Str::limit($notification->type, 64, ''),
                'signature_valid' => true,
                'payload' => $notification->payload,
                'status' => WebhookStatus::Received,
                'ip' => $ip,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = PaymentWebhook::query()->where('provider', $provider)->where('provider_event_id', $notification->eventId)->firstOrFail();
            PaymentWebhook::query()->whereKey($existing->id)->increment('deliveries');

            return $existing;
        }
    }

    /** @return array{0: WebhookStatus, 1: string, 2: array<string, int|null>} */
    private function dispatch(WebhookNotification $notification): array
    {
        if ($notification->payment !== null) {
            $intent = PaymentIntent::acrossTenants()
                ->where('provider_reference', $notification->payment->reference)
                ->first();
            if ($intent === null || $notification->payment->reference === '') {
                return [WebhookStatus::Ignored, 'unknown_payment', []];
            }
            $links = ['organization_id' => $intent->organization_id, 'payment_intent_id' => $intent->id];
            $outcome = $this->inTenant($intent->organization_id, fn () => ($this->applyPayment)($intent, $notification->payment, 'webhook'));

            return [WebhookStatus::Processed, 'payment_'.$outcome, $links];
        }

        if ($notification->refund !== null) {
            $refund = Refund::acrossTenants()->where('provider_reference', $notification->refund->reference)->first();
            if ($refund === null || $notification->refund->reference === '') {
                return [WebhookStatus::Ignored, 'unknown_refund', []];
            }
            $links = ['organization_id' => $refund->organization_id, 'refund_id' => $refund->id];
            $outcome = $this->inTenant($refund->organization_id, fn () => ($this->settleRefund)($refund, $notification->refund, 'webhook'));

            return [WebhookStatus::Processed, 'refund_'.$outcome, $links];
        }

        return [WebhookStatus::Ignored, 'unsupported_event_type', []];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inTenant(int $organizationId, callable $callback): mixed
    {
        return $this->tenant->runAs(Organization::query()->findOrFail($organizationId), $callback);
    }
}
