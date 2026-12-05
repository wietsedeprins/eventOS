<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Offline budgets (docs/OFFLINE-PROTOCOL.md §Reserveringen). Preparation only: credit is
 * moved between the wallet's sub-accounts, offline spending is not settled yet.
 *
 *  reserve: D 2100.W / C 2110.W — the amount can no longer be spent online.
 *  release: D 2110.W / C 2100.W — the unused part returns (manually or on expiry).
 */
final class ManageReservations
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{reservation: WalletReservation, created: bool} */
    public function reserve(Wallet $wallet, int $amount, string $idempotencyKey, User|Visitor $actor, ?VisitorDevice $device = null): array
    {
        $result = DB::transaction(function () use ($wallet, $amount, $idempotencyKey, $actor, $device): array {
            /** @var Wallet $locked */
            $locked = Wallet::query()->with('event')->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $existing = WalletReservation::query()->where('wallet_id', $locked->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ($existing->amount !== $amount) {
                    throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een ander bedrag.', 422);
                }

                return ['reservation' => $existing, 'created' => false];
            }
            if (! $locked->isActive()) {
                throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
            }

            $max = (int) config('eventos.reservations.max_amount');
            $active = (int) WalletReservation::query()->where('wallet_id', $locked->id)->whereNull('local_server_id')->where('status', WalletReservation::ACTIVE)->sum('amount');
            if ($active + $amount > $max) {
                throw new DomainRuleViolation('reservation_limit', "Het offline budget mag samen maximaal {$max} cent bedragen.", 422);
            }

            $reservation = new WalletReservation([
                'wallet_id' => $locked->id,
                'amount' => $amount,
                'visitor_device_id' => $device?->id,
                'idempotency_key' => $idempotencyKey,
                'expires_at' => now()->addHours((int) config('eventos.reservations.ttl_hours')),
            ]);
            $reservation->uuid = $reservation->newUniqueId();

            $reservation->journal_entry_id = $this->ledger->post(
                (new JournalEntryDraft($locked->event, 'offline_reservation', 'wallet_reservation', $reservation->uuid, 'Offline budget gereserveerd'))
                    ->debit(AccountCode::WalletCredit, $amount, $locked)
                    ->credit(AccountCode::OfflineReserved, $amount, $locked)
                    ->by($actor instanceof User ? 'user' : 'visitor', $actor->uuid)
            )->id;
            $reservation->save();

            return ['reservation' => $reservation, 'created' => true];
        }, 3);

        if ($result['created']) {
            $this->audit->record('reservation.created', $result['reservation'], ['wallet' => $wallet->uuid, 'amount' => $amount], null, $actor);
        }

        return $result;
    }

    /** Release the unused part of an active reservation. Idempotent: a released reservation is returned as-is. */
    public function release(WalletReservation $reservation, string $status = WalletReservation::RELEASED, User|Visitor|null $actor = null): WalletReservation
    {
        $changed = false;
        $reservation = DB::transaction(function () use ($reservation, $status, $actor, &$changed): WalletReservation {
            /** @var Wallet $wallet */
            $wallet = Wallet::query()->with('event')->whereKey($reservation->wallet_id)->lockForUpdate()->firstOrFail();
            /** @var WalletReservation $locked */
            $locked = WalletReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== WalletReservation::ACTIVE) {
                return $locked;
            }
            if ($locked->local_server_id !== null) {
                // Held by a local server: only settled through the Edge API (ManageAllocations).
                throw new DomainRuleViolation('held_by_local_server', 'Dit offline budget wordt beheerd door een Local Server en kan enkel daar worden afgerekend.');
            }

            $entryId = null;
            if ($locked->remaining() > 0) {
                $entryId = $this->ledger->post(
                    (new JournalEntryDraft($wallet->event, 'offline_release', 'wallet_reservation_release', $locked->uuid, $status === WalletReservation::EXPIRED ? 'Offline budget verlopen' : 'Offline budget vrijgegeven'))
                        ->debit(AccountCode::OfflineReserved, $locked->remaining(), $wallet)
                        ->credit(AccountCode::WalletCredit, $locked->remaining(), $wallet)
                        ->by($actor instanceof User ? 'user' : ($actor instanceof Visitor ? 'visitor' : 'system'), $actor?->uuid)
                )->id;
            }
            $locked->forceFill(['status' => $status, 'release_journal_entry_id' => $entryId, 'released_at' => now()])->save();
            $changed = true;

            return $locked;
        }, 3);

        if ($changed) {
            $this->audit->record('reservation.'.$status, $reservation, ['amount' => $reservation->remaining()], null, $actor);
        }

        return $reservation;
    }
}
