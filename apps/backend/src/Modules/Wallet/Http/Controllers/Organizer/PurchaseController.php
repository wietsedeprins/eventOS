<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers\Organizer;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\RecordPurchase;
use EventOS\Modules\Wallet\Http\Resources\PurchaseResource;
use EventOS\Modules\Wallet\Models\Purchase;
use EventOS\Modules\Wallet\Qr\QrCodeVerifier;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class PurchaseController
{
    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('viewWallets', $event);
        $data = $request->validate([
            'wallet' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $purchases = Purchase::query()->with('wallet')
            ->where('event_id', $event->id)
            ->when($data['wallet'] ?? null, fn ($q, $w) => $q->whereHas('wallet', fn ($w2) => $w2->where('uuid', $w)))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($data['limit'] ?? 50));

        return PurchaseResource::collection($purchases);
    }

    /** Register a sale paid with a wallet, identified by its uuid or its QR code. */
    public function store(Request $request, Organization $organization, Event $event, RecordPurchase $record, QrCodeVerifier $verifier): JsonResponse
    {
        Gate::authorize('createSales', $event);
        $key = IdempotencyKey::from($request);
        $data = $request->validate([
            'wallet' => ['required_without:qr', 'nullable', 'uuid'],
            'qr' => ['required_without:wallet', 'nullable', 'string', 'max:200'],
            'point_of_sale' => ['nullable', 'string', 'max:80'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.description' => ['required', 'string', 'max:120'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'lines.*.unit_price' => ['required', 'integer', 'min:0', 'max:100000'],
            'lines.*.vat_rate' => ['required', 'in:'.implode(',', RecordPurchase::VAT_RATES)],
            'lines.*.deposit' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $wallet = isset($data['wallet'])
            ? EventWalletController::find($event, $data['wallet'])
            : ($verifier->resolve((string) $data['qr']) ?? throw ValidationException::withMessages(['qr' => 'Onbekende of verlopen QR-code.']));
        if ($wallet->event_id !== $event->id) {
            throw ValidationException::withMessages(['qr' => 'Deze wallet hoort niet bij dit evenement.']);
        }

        /** @var User $user */
        $user = $request->user();
        $result = $record($event, $wallet, $data['lines'], $key, $user, $data['point_of_sale'] ?? null);

        return response()->json(['data' => PurchaseResource::make($result['purchase']->load('wallet'))], $result['created'] ? 201 : 200);
    }

    public function show(Organization $organization, Event $event, string $purchase): PurchaseResource
    {
        Gate::authorize('viewWallets', $event);

        return PurchaseResource::make(self::find($event, $purchase)->load('wallet'));
    }

    public static function find(Event $event, string $uuid): Purchase
    {
        return Purchase::query()->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
    }
}
