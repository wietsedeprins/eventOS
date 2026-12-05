<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Edge\Models\AllocationRequest;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflinePolicy;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Models\SyncAnomaly;
use EventOS\Modules\Edge\Support\Protocol;
use EventOS\Modules\Edge\Support\SignedDocument;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Wallet\Enums\MediumStatus;
use EventOS\Modules\Wallet\Enums\WalletStatus;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Modules\Wallet\Models\WalletMedium;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Offline allocations: the ONLY money a local server may authorize payments against.
 *
 * An allocation is a wallet reservation held by one local server (D 2100.W / C 2110.W): the
 * amount can no longer be spent anywhere else, so a payment authorized offline is always
 * covered. The local server spends it down locally; the cloud books each synced payment from
 * 2110.W and releases only `amount − consumed` once the server has reported every payment.
 */
final class ManageAllocations
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly SignedDocument $documents,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Allocate up to the policy's per-wallet budget for every eligible wallet of the event
     * (active, with an active QR medium and available credit). Idempotent per key.
     *
     * @return array{allocations: list<array<string, mixed>>, more: bool}
     */
    public function allocate(LocalServer $server, string $idempotencyKey): array
    {
        /** @var AllocationRequest|null $previous */
        $previous = AllocationRequest::query()->where('local_server_id', $server->id)->where('idempotency_key', $idempotencyKey)->first();
        if ($previous !== null) {
            return ['allocations' => $this->grants($server, WalletReservation::query()->whereIn('uuid', $previous->allocation_uuids)->get()), 'more' => false];
        }

        /** @var Event $event */
        $event = Event::query()->findOrFail($server->event_id);
        if (! in_array($event->status, [EventStatus::Published, EventStatus::Live], true)) {
            throw new DomainRuleViolation('event_not_open', 'Offline budgetten kunnen enkel voor een gepubliceerd of lopend evenement.');
        }
        $policy = OfflinePolicy::for($event);
        $limit = (int) config('eventos.edge.max_allocations_per_request');

        $held = WalletReservation::query()->where('local_server_id', $server->id)->where('status', WalletReservation::ACTIVE)
            ->whereNull('recall_requested_at')->groupBy('wallet_id')->selectRaw('wallet_id, SUM(amount - consumed_amount) AS remaining')
            ->pluck('remaining', 'wallet_id');

        $candidates = Wallet::query()
            ->where('event_id', $event->id)
            ->where('status', WalletStatus::Active->value)
            ->whereHas('media', fn ($q) => $q->where('type', WalletMedium::TYPE_QR)->where('status', MediumStatus::Active->value))
            ->whereIn('id', WalletAccount::query()->where('type', WalletAccount::AVAILABLE)->where('balance', '>', 0)->select('wallet_id'))
            ->whereNotIn('id', WalletReservation::query()->whereNotNull('recall_requested_at')
                ->where('recall_requested_at', '>', now()->subHours((int) config('eventos.edge.recall_cooldown_hours')))->select('wallet_id'))
            ->orderBy('id')
            ->get(['id']);

        $created = [];
        $more = false;
        foreach ($candidates as $candidate) {
            if (($policy->wallet_allocation_amount - (int) ($held[$candidate->id] ?? 0)) <= 0) {
                continue;
            }
            if (count($created) >= $limit) {
                $more = true;
                break;
            }
            $reservation = $this->allocateWallet($server, $event, $candidate->id, $policy, $idempotencyKey);
            if ($reservation !== null) {
                $created[] = $reservation;
            }
        }

        try {
            AllocationRequest::query()->create([
                'local_server_id' => $server->id,
                'idempotency_key' => $idempotencyKey,
                'allocation_uuids' => array_map(fn (WalletReservation $r) => $r->uuid, $created),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent retry with the same key won; its allocations are returned to it.
        }
        if ($created !== []) {
            $this->audit->record('offline_allocations.created', $server, ['count' => count($created), 'amount' => array_sum(array_map(fn ($r) => $r->amount, $created))], null, null);
        }

        return ['allocations' => $this->grants($server, new Collection($created)), 'more' => $more];
    }

    private function allocateWallet(LocalServer $server, Event $event, int $walletId, OfflinePolicy $policy, string $idempotencyKey): ?WalletReservation
    {
        return DB::transaction(function () use ($server, $event, $walletId, $policy, $idempotencyKey): ?WalletReservation {
            /** @var Wallet $wallet */
            $wallet = Wallet::query()->whereKey($walletId)->lockForUpdate()->firstOrFail();
            if (! $wallet->isActive()) {
                return null;
            }
            $available = (int) WalletAccount::query()->where('wallet_id', $wallet->id)->where('type', WalletAccount::AVAILABLE)->value('balance');
            $held = (int) WalletReservation::query()->where('wallet_id', $wallet->id)->where('local_server_id', $server->id)
                ->where('status', WalletReservation::ACTIVE)->whereNull('recall_requested_at')->selectRaw('COALESCE(SUM(amount - consumed_amount), 0) AS r')->value('r');
            $amount = min($available, $policy->wallet_allocation_amount - $held);
            if ($amount <= 0) {
                return null;
            }

            $reservation = new WalletReservation([
                'wallet_id' => $wallet->id,
                'purpose' => 'offline_allocation',
                'amount' => $amount,
                'local_server_id' => $server->id,
                'idempotency_key' => substr('edge:'.$server->id.':'.$idempotencyKey, 0, 64),
                'expires_at' => now()->addMinutes($policy->allocation_ttl_minutes),
            ]);
            $reservation->uuid = $reservation->newUniqueId();
            $reservation->journal_entry_id = $this->ledger->post(
                (new JournalEntryDraft($event, 'offline_allocation', 'wallet_reservation', $reservation->uuid, 'Offline budget toegewezen aan Local Server '.$server->name))
                    ->debit(AccountCode::WalletCredit, $amount, $wallet)
                    ->credit(AccountCode::OfflineReserved, $amount, $wallet)
                    ->by('local_server', $server->uuid)
            )->id;
            $reservation->save();

            return $reservation;
        }, 3);
    }

    /**
     * Signed grants; QR medium secrets travel along so the local server can verify the
     * visitor's rotating EOS1 code without the cloud (docs/OFFLINE-PROTOCOL.md §6.2).
     *
     * @param  Collection<int, WalletReservation>  $reservations
     * @return list<array<string, mixed>>
     */
    public function grants(LocalServer $server, Collection $reservations): array
    {
        $wallets = Wallet::query()->with(['media' => fn ($q) => $q->where('type', WalletMedium::TYPE_QR)->where('status', MediumStatus::Active->value)])
            ->whereIn('id', $reservations->pluck('wallet_id'))->get()->keyBy('id');
        /** @var Event $event */
        $event = Event::query()->findOrFail($server->event_id);

        return $reservations->map(function (WalletReservation $r) use ($wallets, $server, $event): array {
            /** @var Wallet $wallet */
            $wallet = $wallets[$r->wallet_id];

            return $this->documents->sign([
                'v' => Protocol::VERSION,
                'type' => 'allocation',
                'allocation' => $r->uuid,
                'server' => $server->uuid,
                'event' => $event->uuid,
                'wallet' => $wallet->uuid,
                'amount' => $r->amount,
                'currency' => $wallet->currency,
                'expires_at' => Protocol::time($r->expires_at),
                'media' => $wallet->media->map(fn (WalletMedium $m) => ['uuid' => $m->uuid, 'secret' => $m->secret_encrypted])->values()->all(),
            ]);
        })->values()->all();
    }

    /**
     * State of the server's allocations as the cloud sees it. `recall` tells the server to stop
     * spending an allocation and release it (organizer recall, blocked wallet).
     *
     * @return list<array<string, mixed>>
     */
    public function states(LocalServer $server): array
    {
        $rows = WalletReservation::query()->where('local_server_id', $server->id)
            ->where(fn ($q) => $q->where('status', WalletReservation::ACTIVE)->orWhere('updated_at', '>=', now()->subDay()))
            ->orderBy('id')->get();
        $wallets = Wallet::query()->whereIn('id', $rows->pluck('wallet_id'))->get(['id', 'uuid', 'status'])->keyBy('id');

        return $rows->map(fn (WalletReservation $r) => [
            'allocation' => $r->uuid,
            'wallet' => $wallets[$r->wallet_id]->uuid,
            'status' => $r->status,
            'amount' => $r->amount,
            'consumed_amount' => $r->consumed_amount,
            'transaction_count' => $r->transaction_count,
            'expires_at' => Protocol::time($r->expires_at),
            'recall' => $r->status === WalletReservation::ACTIVE && ($r->recall_requested_at !== null || ! $wallets[$r->wallet_id]->isActive()),
        ])->all();
    }

    /**
     * The local server reports what it consumed. Only when that matches every synced payment of
     * the allocation exactly (and no conflict is open) is the rest returned to the wallet:
     * D 2110.W / C 2100.W of `amount − consumed`. Idempotent.
     */
    public function release(LocalServer $server, WalletReservation $reservation, int $consumed, int $count): WalletReservation
    {
        if ($reservation->local_server_id !== $server->id) {
            throw new DomainRuleViolation('allocation_not_found', 'Onbekende allocatie.', 404);
        }

        return $this->settle($reservation, function (WalletReservation $locked) use ($consumed, $count): void {
            $known = OfflineTransaction::query()->where('wallet_reservation_id', $locked->id)
                ->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total, SUM(status = ?) AS open', [OfflineTransaction::CONFLICT])->first();
            if ((int) $known->total !== $consumed || (int) $known->n !== $count) {
                // Records of this allocation in quarantine (Sprint 8) explain the difference; the
                // allocation then stays open until a person decides, or expires on cloud figures.
                $quarantined = SyncAnomaly::query()->where('allocation_uuid', $locked->uuid)->where('kind', SyncAnomaly::QUARANTINE)
                    ->where('status', SyncAnomaly::OPEN)->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount')->first();
                throw new DomainRuleViolation('unsynced_transactions', 'De cloud kent nog niet alle betalingen van deze allocatie. Synchroniseer eerst.', 409, [
                    'cloud_consumed' => (int) $known->total, 'cloud_transaction_count' => (int) $known->n,
                    'quarantined_count' => (int) ($quarantined->n ?? 0), 'quarantined_amount' => (int) ($quarantined->amount ?? 0),
                ]);
            }
            if ((int) $known->open > 0) {
                throw new DomainRuleViolation('unresolved_conflicts', 'Deze allocatie heeft conflicten die eerst door de organisator beoordeeld moeten worden.', 409);
            }
        }, WalletReservation::SETTLED, 'local_server', $server->uuid);
    }

    /**
     * Organizer: stop offline spending for the allocation's wallet. Every active allocation of
     * that wallet is recalled (the local server freezes and settles them) and the wallet gets no
     * new allocation for recall_cooldown_hours — e.g. before refunding the visitor's credit.
     */
    public function recall(WalletReservation $reservation, User $user): WalletReservation
    {
        $recalled = WalletReservation::query()->where('wallet_id', $reservation->wallet_id)->whereNotNull('local_server_id')
            ->where('status', WalletReservation::ACTIVE)->whereNull('recall_requested_at')
            ->update(['recall_requested_at' => now()]);
        if ($recalled > 0) {
            $this->audit->record('offline_allocation.recall_requested', $reservation, ['allocations' => $recalled], null, $user);
        }

        return $reservation->refresh();
    }

    /**
     * Maintenance: an allocation whose server never settled it is released once
     * expires_at + settle_grace has passed, on the cloud's own figures. Payments that arrive
     * later become conflicts (allocation_closed).
     */
    public function expire(WalletReservation $reservation): WalletReservation
    {
        return $this->settle($reservation, fn () => null, WalletReservation::EXPIRED, 'system', null);
    }

    private function settle(WalletReservation $reservation, callable $guard, string $status, string $actorType, ?string $actorUuid): WalletReservation
    {
        $changed = false;
        $result = DB::transaction(function () use ($reservation, $guard, $status, $actorType, $actorUuid, &$changed): WalletReservation {
            /** @var Wallet $wallet */
            $wallet = Wallet::query()->with('event')->whereKey($reservation->wallet_id)->lockForUpdate()->firstOrFail();
            /** @var WalletReservation $locked */
            $locked = WalletReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== WalletReservation::ACTIVE) {
                return $locked;
            }
            $guard($locked);

            $entryId = null;
            if ($locked->remaining() > 0) {
                $entryId = $this->ledger->post(
                    (new JournalEntryDraft($wallet->event, 'offline_release', 'wallet_reservation_release', $locked->uuid, 'Offline budget afgerekend en vrijgegeven'))
                        ->debit(AccountCode::OfflineReserved, $locked->remaining(), $wallet)
                        ->credit(AccountCode::WalletCredit, $locked->remaining(), $wallet)
                        ->by($actorType, $actorUuid)
                )->id;
            }
            $locked->forceFill(['status' => $status, 'release_journal_entry_id' => $entryId, 'released_at' => now()])->save();
            $changed = true;

            return $locked;
        }, 3);

        if ($changed) {
            $this->audit->record('offline_allocation.'.$status, $result, ['consumed' => $result->consumed_amount, 'released' => $result->remaining(), 'transactions' => $result->transaction_count], null, null);
        }

        return $result;
    }
}
