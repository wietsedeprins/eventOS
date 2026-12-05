<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Http\Controllers;

use EventOS\Modules\Payments\Actions\ProcessPaymentWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/webhooks/payments/{provider}. Public, authenticated by the provider's
 * signature only. 2xx tells the provider to stop retrying; 5xx makes it retry.
 */
final class PaymentWebhookController
{
    public function __invoke(Request $request, string $provider, ProcessPaymentWebhook $process): JsonResponse
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        $result = $process($provider, $request->getContent(), $headers, $request->ip());

        return response()->json(['result' => $result['result']], $result['http']);
    }
}
