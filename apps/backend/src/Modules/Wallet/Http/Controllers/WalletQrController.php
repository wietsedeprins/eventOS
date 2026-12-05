<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Wallet\Actions\ManageQrCode;
use EventOS\Modules\Wallet\Http\Resources\QrMediumResource;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class WalletQrController
{
    public function __construct(private readonly ManageQrCode $qr) {}

    /** Status of the personal QR code (never the secret). */
    public function show(Wallet $wallet): JsonResponse
    {
        return response()->json(['data' => QrMediumResource::summary($wallet->activeQrMedium()->first())]);
    }

    /** Issue a QR code, or renew it: the previous one stops working immediately. */
    public function store(Request $request, Wallet $wallet): JsonResponse
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        /** @var VisitorDevice|null $device */
        $device = $request->attributes->get('visitor_device');

        $result = $this->qr->issue($visitor, $wallet, $device);

        return response()->json(['data' => QrMediumResource::withSecret($result['medium'], $result['secret'])], 201);
    }

    /** Block the QR code (lost or stolen phone). A new one can be issued afterwards. */
    public function block(Request $request, Wallet $wallet): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', Rule::in(['lost', 'stolen', 'other'])]]);
        /** @var Visitor $visitor */
        $visitor = $request->user();

        return response()->json(['data' => QrMediumResource::summary($this->qr->block($visitor, $wallet, $data['reason']))]);
    }
}
