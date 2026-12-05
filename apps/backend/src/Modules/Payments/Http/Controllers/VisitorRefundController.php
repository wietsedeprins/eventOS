<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Http\Controllers;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Payments\Actions\RequestWalletRefund;
use EventOS\Modules\Payments\Http\Resources\RefundResource;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The visitor asks for their (online paid) credit back. {wallet} only resolves their own wallets. */
final class VisitorRefundController
{
    public function index(Wallet $wallet): AnonymousResourceCollection
    {
        return RefundResource::collection(Refund::query()->where('wallet_id', $wallet->id)->orderByDesc('id')->limit(50)->get());
    }

    public function store(Request $request, Wallet $wallet, RequestWalletRefund $refund): JsonResponse
    {
        $key = IdempotencyKey::from($request);
        $data = $request->validate(['amount' => ['nullable', 'integer', 'min:1']]);
        /** @var Visitor $visitor */
        $visitor = $request->user();

        $refunds = $refund($wallet, isset($data['amount']) ? (int) $data['amount'] : null, $key, $visitor, 'Aangevraagd door bezoeker');

        return response()->json(['data' => RefundResource::collection($refunds)], 201);
    }
}
