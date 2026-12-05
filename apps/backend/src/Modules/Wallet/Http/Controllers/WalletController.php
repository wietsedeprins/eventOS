<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Events\Http\Controllers\PublicEventController;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Wallet\Actions\SelectEventWallet;
use EventOS\Modules\Wallet\Http\Resources\WalletResource;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class WalletController
{
    /** All wallets of the visitor, across organizations (each one only shows its own event). */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();

        $wallets = Wallet::acrossTenants()
            ->where('visitor_id', $visitor->id)
            ->with(['event.organization.branding', 'accounts', 'activeQrMedium'])
            ->latest('id')
            ->limit(100)
            ->get();

        return WalletResource::collection($wallets);
    }

    public function show(Wallet $wallet): WalletResource
    {
        return WalletResource::make($wallet->load('activeQrMedium'));
    }

    /** Select an event: opens the wallet for it (201) or returns the existing one (200). */
    public function select(Request $request, string $event, SelectEventWallet $select): JsonResponse
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        $result = $select($visitor, PublicEventController::findVisible($event));

        $wallet = $result['wallet']->load(['event.organization.branding', 'accounts', 'activeQrMedium']);

        return WalletResource::make($wallet)->response()->setStatusCode($result['created'] ? 201 : 200);
    }
}
