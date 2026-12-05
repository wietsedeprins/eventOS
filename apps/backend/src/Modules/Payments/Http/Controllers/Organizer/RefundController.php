<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Http\Controllers\Organizer;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Payments\Actions\RefundPurchase;
use EventOS\Modules\Payments\Actions\RequestWalletRefund;
use EventOS\Modules\Payments\Http\Resources\RefundResource;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Http\Controllers\Organizer\EventWalletController;
use EventOS\Modules\Wallet\Http\Controllers\Organizer\PurchaseController;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class RefundController
{
    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('viewWallets', $event);
        $limit = (int) ($request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:200']])['limit'] ?? 50);

        $refunds = Refund::query()->with(['purchase', 'paymentIntent'])
            ->whereIn('wallet_id', Wallet::query()->where('event_id', $event->id)->select('id'))
            ->orderByDesc('id')
            ->cursorPaginate($limit);

        return RefundResource::collection($refunds);
    }

    /** Cancel a sale fully (no amount) or partly; the amount returns to the wallet. */
    public function purchase(Request $request, Organization $organization, Event $event, string $purchase, RefundPurchase $refund): JsonResponse
    {
        Gate::authorize('createRefunds', $event);
        $key = IdempotencyKey::from($request);
        $data = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:160'],
        ]);
        /** @var User $user */
        $user = $request->user();

        $result = $refund(PurchaseController::find($event, $purchase), isset($data['amount']) ? (int) $data['amount'] : null, $key, $user, $data['reason'] ?? null);

        return response()->json(['data' => RefundResource::make($result['refund']->load(['purchase', 'paymentIntent']))], $result['created'] ? 201 : 200);
    }

    /** Pay wallet credit back to the visitor through the payment provider. */
    public function wallet(Request $request, Organization $organization, Event $event, string $eventWallet, RequestWalletRefund $refund): JsonResponse
    {
        Gate::authorize('createRefunds', $event);
        $key = IdempotencyKey::from($request);
        $data = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:160'],
        ]);
        /** @var User $user */
        $user = $request->user();

        $refunds = $refund(EventWalletController::find($event, $eventWallet), isset($data['amount']) ? (int) $data['amount'] : null, $key, $user, $data['reason'] ?? null);

        return response()->json(['data' => RefundResource::collection($refunds->load(['purchase', 'paymentIntent']))], 201);
    }
}
