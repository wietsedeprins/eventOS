<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Payments\Actions\ApplyPaymentUpdate;
use EventOS\Modules\Payments\Actions\StartTopupPayment;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class TopupController
{
    /**
     * Start an online top-up (amount in cents): returns the provider's checkout URL. Requires
     * an Idempotency-Key header so a retry never creates a second payment.
     */
    public function store(Request $request, Wallet $wallet, StartTopupPayment $start): JsonResponse
    {
        $key = IdempotencyKey::from($request);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:'.config('eventos.visitor.topup_min'), 'max:'.config('eventos.visitor.topup_max')],
            'return_url' => ['nullable', 'string', 'max:500', 'regex:/^(eventos|https):\/\//'],
        ]);

        /** @var Visitor $visitor */
        $visitor = $request->user();
        $result = $start($visitor, $wallet, (int) $data['amount'], $key, $data['return_url'] ?? null);

        return response()->json(['data' => self::present($result['topup'], $result['intent'])], $result['created'] ? 201 : 200);
    }

    /**
     * Status of a top-up. While the payment is open the provider is asked directly, so the
     * app gets the result even when a webhook is late.
     */
    public function show(Wallet $wallet, string $topup, PaymentProviderManager $providers, ApplyPaymentUpdate $apply): JsonResponse
    {
        /** @var Topup $model */
        $model = Topup::query()->where('wallet_id', $wallet->id)->where('uuid', $topup)->firstOrFail();
        $intent = PaymentIntent::query()->where('topup_id', $model->id)->first();

        if ($intent !== null && $intent->status === PaymentIntentStatus::Pending && $intent->provider_reference !== null) {
            try {
                $apply($intent, $providers->provider($intent->provider)->getPayment($intent->provider_reference), 'poll');
                $intent->refresh();
                $model->refresh();
            } catch (Throwable $e) {
                report($e); // provider unreachable: answer with what we know
            }
        }

        return response()->json(['data' => self::present($model, $intent)]);
    }

    /** @return array<string, mixed> */
    public static function present(Topup $topup, ?PaymentIntent $intent = null): array
    {
        return [
            'id' => $topup->uuid,
            'amount' => $topup->amount,
            'currency' => $topup->currency,
            'status' => $topup->status->value,
            'channel' => $topup->channel,
            'failure_reason' => $topup->failure_reason,
            'expires_at' => $topup->expires_at?->toIso8601ZuluString(),
            'payment' => $intent === null ? null : [
                'id' => $intent->uuid,
                'provider' => $intent->provider,
                'status' => $intent->status->value,
                'checkout_url' => $intent->status === PaymentIntentStatus::Pending ? $intent->checkout_url : null,
                'payment_method' => $intent->payment_method,
            ],
            'created_at' => $topup->created_at->toIso8601ZuluString(),
        ];
    }
}
