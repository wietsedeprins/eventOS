<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Wallet\Actions\PrepareTopup;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class TopupController
{
    /**
     * Prepare a top-up (amount in cents). Requires an Idempotency-Key header so a retry
     * after a dropped connection never creates a second top-up.
     */
    public function store(Request $request, Wallet $wallet, PrepareTopup $prepare): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');
        if (preg_match('/^[A-Za-z0-9_\-]{16,64}$/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => 'De header Idempotency-Key (16–64 tekens) is verplicht.']);
        }

        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:'.config('eventos.visitor.topup_min'), 'max:'.config('eventos.visitor.topup_max')],
        ]);

        /** @var Visitor $visitor */
        $visitor = $request->user();
        $result = $prepare($visitor, $wallet, (int) $data['amount'], $key);

        return response()->json(['data' => self::present($result['topup'])], $result['created'] ? 201 : 200);
    }

    /** @return array<string, mixed> */
    public static function present(Topup $topup): array
    {
        return [
            'id' => $topup->uuid,
            'amount' => $topup->amount,
            'currency' => $topup->currency,
            'status' => $topup->status->value,
            'channel' => $topup->channel,
            'expires_at' => $topup->expires_at?->toIso8601ZuluString(),
            // No payment provider yet: the app shows that payment is not available.
            'payment' => null,
            'created_at' => $topup->created_at->toIso8601ZuluString(),
        ];
    }
}
