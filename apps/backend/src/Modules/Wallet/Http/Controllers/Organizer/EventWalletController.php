<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers\Organizer;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Privacy\AccessLog;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\ChangeWalletStatus;
use EventOS\Modules\Wallet\Actions\RecordPosTopup;
use EventOS\Modules\Wallet\Http\Controllers\TopupController;
use EventOS\Modules\Wallet\Http\Resources\OrganizerWalletResource;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Qr\QrCodeVerifier;
use EventOS\Modules\Wallet\WalletStatement;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/** Wallets of an event, for the organizer (tenant-scoped; wallets of other events are 404). */
final class EventWalletController
{
    public function index(Request $request, Organization $organization, Event $event, AccessLog $access): AnonymousResourceCollection
    {
        Gate::authorize('viewWallets', $event);
        $data = $request->validate([
            'status' => ['nullable', 'in:active,blocked,closed'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $wallets = Wallet::query()->with(['visitor', 'accounts'])
            ->where('event_id', $event->id)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($data['limit'] ?? 50));
        $access->record('visitor', null, 'list', count($wallets->items()));

        return OrganizerWalletResource::collection($wallets);
    }

    public function show(Organization $organization, Event $event, string $eventWallet, AccessLog $access): OrganizerWalletResource
    {
        Gate::authorize('viewWallets', $event);
        $wallet = self::find($event, $eventWallet)->load(['visitor', 'accounts']);
        $access->record('visitor', $wallet->visitor?->uuid, 'view');

        return OrganizerWalletResource::make($wallet);
    }

    /** Identify a wallet at the POS by its rotating QR code. */
    public function lookup(Request $request, Organization $organization, Event $event, QrCodeVerifier $verifier): OrganizerWalletResource
    {
        if (! Gate::allows('createSales', $event) && ! Gate::allows('topupWallets', $event)) {
            Gate::authorize('viewWallets', $event);
        }
        $code = (string) $request->validate(['qr' => ['required', 'string', 'max:200']])['qr'];
        $wallet = $verifier->resolve($code);
        abort_if($wallet === null || $wallet->event_id !== $event->id, 404, 'Onbekende of verlopen QR-code.');

        // At the register: balance and status only, no personal data of the visitor.
        return OrganizerWalletResource::make($wallet->load('accounts'));
    }

    public function transactions(Request $request, Organization $organization, Event $event, string $eventWallet, WalletStatement $statement, AccessLog $access): JsonResponse
    {
        Gate::authorize('viewWallets', $event);
        $data = $request->validate([
            'before' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $wallet = self::find($event, $eventWallet)->load('visitor');
        $access->record('visitor', $wallet->visitor?->uuid, 'view');

        return response()->json($statement->page($wallet, $data['before'] ?? null, (int) ($data['limit'] ?? 50)));
    }

    public function block(Request $request, Organization $organization, Event $event, string $eventWallet, ChangeWalletStatus $status): OrganizerWalletResource
    {
        Gate::authorize('manageWallets', $event);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason'];
        /** @var User $user */
        $user = $request->user();

        return OrganizerWalletResource::make($status->block(self::find($event, $eventWallet), $reason, $user)->load(['visitor', 'accounts']));
    }

    public function unblock(Request $request, Organization $organization, Event $event, string $eventWallet, ChangeWalletStatus $status): OrganizerWalletResource
    {
        Gate::authorize('manageWallets', $event);
        /** @var User $user */
        $user = $request->user();

        return OrganizerWalletResource::make($status->unblock(self::find($event, $eventWallet), $user)->load(['visitor', 'accounts']));
    }

    /** Top-up at the cash register (cash or card terminal). */
    public function topup(Request $request, Organization $organization, Event $event, string $eventWallet, RecordPosTopup $record): JsonResponse
    {
        Gate::authorize('topupWallets', $event);
        $key = IdempotencyKey::from($request);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:100', 'max:50000'],
            'channel' => ['required', 'in:pos_cash,pos_card'],
        ]);
        /** @var User $user */
        $user = $request->user();

        $result = $record(self::find($event, $eventWallet), (int) $data['amount'], $data['channel'], $key, $user);

        return response()->json(['data' => TopupController::present($result['topup'])], $result['created'] ? 201 : 200);
    }

    public static function find(Event $event, string $uuid): Wallet
    {
        return Wallet::query()->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
    }
}
