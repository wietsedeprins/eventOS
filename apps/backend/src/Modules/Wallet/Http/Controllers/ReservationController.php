<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Wallet\Actions\ManageReservations;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Offline budgets of the visitor's own wallet (preparation for offline payments; spending
 * them offline is not possible yet).
 */
final class ReservationController
{
    public function index(Wallet $wallet): JsonResponse
    {
        $reservations = WalletReservation::query()->where('wallet_id', $wallet->id)->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => $reservations->map(fn ($r) => self::present($r))->values()]);
    }

    public function store(Request $request, Wallet $wallet, ManageReservations $reservations): JsonResponse
    {
        $key = IdempotencyKey::from($request);
        $amount = (int) $request->validate(['amount' => ['required', 'integer', 'min:100', 'max:'.config('eventos.reservations.max_amount')]])['amount'];
        /** @var Visitor $visitor */
        $visitor = $request->user();
        $device = self::device($request);

        $result = $reservations->reserve($wallet, $amount, $key, $visitor, $device);

        return response()->json(['data' => self::present($result['reservation'])], $result['created'] ? 201 : 200);
    }

    public function release(Request $request, Wallet $wallet, string $reservation, ManageReservations $reservations): JsonResponse
    {
        $model = WalletReservation::query()->where('wallet_id', $wallet->id)->where('uuid', $reservation)->firstOrFail();
        /** @var Visitor $visitor */
        $visitor = $request->user();

        return response()->json(['data' => self::present($reservations->release($model, WalletReservation::RELEASED, $visitor))]);
    }

    /** @return array<string, mixed> */
    public static function present(WalletReservation $r): array
    {
        return [
            'id' => $r->uuid,
            'amount' => $r->amount,
            'consumed_amount' => $r->consumed_amount,
            'status' => $r->status,
            'expires_at' => $r->expires_at->toIso8601ZuluString(),
            'released_at' => $r->released_at?->toIso8601ZuluString(),
            'created_at' => $r->created_at->toIso8601ZuluString(),
        ];
    }

    private static function device(Request $request): ?VisitorDevice
    {
        $name = (string) $request->user()?->currentAccessToken()?->name;

        return Str::startsWith($name, 'visitor_device:')
            ? VisitorDevice::query()->where('uuid', Str::after($name, 'visitor_device:'))->first()
            : null;
    }
}
