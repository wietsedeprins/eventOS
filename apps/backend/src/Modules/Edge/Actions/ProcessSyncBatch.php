<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflinePolicy;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Models\PosDevice;
use EventOS\Modules\Edge\Models\SyncBatch;
use EventOS\Modules\Edge\Support\Es256;
use EventOS\Modules\Edge\Support\OfflineRecord;
use EventOS\Modules\Edge\Support\Protocol;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\PosAccess;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletMedium;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Modules\Wallet\Qr\QrCode;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Receives payments authorized by a local server (docs/OFFLINE-PROTOCOL.md §8).
 *
 * Per record, in order:
 *  1. shape; device and server signatures over the exact payload bytes; device, terminal,
 *     server, event and allocation all bound to each other;
 *  2. idempotency on the tx uuid: the same record again → `duplicate` (original result),
 *     another record with a used tx uuid → `rejected` (tx_reused);
 *  3. chain checks (server seq/prev, device seq/prev, clocks) → review flags;
 *  4. business checks (revoked device, closed/expired/exceeded allocation, prices, QR) →
 *     `conflict`: stored, not booked, waits for an organizer;
 *  5. otherwise `accepted`: booked as an offline sale from the allocation (D 2110.W) and the
 *     allocation's consumed_amount is raised under a row lock.
 *
 * The batch itself is idempotent on batch_uuid (a resent batch gets the stored results).
 * Rejected records are never booked: without a valid signature chain there is no evidence.
 */
final class ProcessSyncBatch
{
    public function __construct(
        private readonly BookOfflineSale $book,
        private readonly AuditLogger $audit,
        private readonly PosAccess $access,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    public function __invoke(LocalServer $server, string $batchUuid, array $records): array
    {
        $requestHash = hash('sha256', json_encode($records, JSON_THROW_ON_ERROR));
        /** @var SyncBatch|null $previous */
        $previous = SyncBatch::query()->where('uuid', $batchUuid)->first();
        if ($previous !== null) {
            if ($previous->local_server_id !== $server->id || $previous->request_hash !== $requestHash) {
                throw new DomainRuleViolation('batch_reused', 'Deze batch_uuid werd al gebruikt voor andere gegevens.', 422);
            }

            return $previous->results;
        }

        /** @var Event $event */
        $event = Event::query()->findOrFail($server->event_id);
        $policy = OfflinePolicy::for($event);
        $results = [];
        foreach ($records as $index => $raw) {
            $results[] = ['index' => $index] + $this->process($server, $event, $policy, $batchUuid, is_array($raw) ? $raw : []);
        }

        try {
            SyncBatch::query()->create(['uuid' => $batchUuid, 'local_server_id' => $server->id, 'request_hash' => $requestHash, 'record_count' => count($records), 'results' => $results]);
        } catch (UniqueConstraintViolationException) {
            // The same batch was processed concurrently; the per-record results are identical.
        }
        LocalServer::query()->whereKey($server->id)->update(['last_sync_at' => now()]);

        $counts = array_count_values(array_column($results, 'status'));
        if (($counts['conflict'] ?? 0) + ($counts['rejected'] ?? 0) > 0) {
            $this->audit->record('edge.sync_issues', $server, ['batch' => $batchUuid] + $counts, null, null);
        }

        return $results;
    }

    /** @param  array<string, mixed>  $raw  @return array<string, mixed> */
    private function process(LocalServer $server, Event $event, OfflinePolicy $policy, string $batchUuid, array $raw): array
    {
        $record = OfflineRecord::parse($raw);
        if ($record === null) {
            return ['tx' => null, 'status' => 'rejected', 'code' => 'malformed'];
        }
        $tx = $record->tx();
        $d = $record->device;
        $s = $record->server;

        $existing = OfflineTransaction::query()->where('uuid', $tx)->first();
        if ($existing !== null) {
            return $existing->record_hash === $record->recordHash() && $existing->device_payload === $record->devicePayload
                ? ['tx' => $tx, 'status' => 'duplicate', 'result' => $existing->status, 'code' => $existing->conflict_code, 'server_seq' => $existing->server_seq]
                : ['tx' => $tx, 'status' => 'rejected', 'code' => 'tx_reused'];
        }

        if ($s['server'] !== $server->uuid || $s['event'] !== $event->uuid || $d['event'] !== $event->uuid
            || $s['tx'] !== $tx || $s['request'] !== $record->requestHash() || $s['amount'] !== $d['amount']) {
            return ['tx' => $tx, 'status' => 'rejected', 'code' => 'binding_mismatch'];
        }
        if ($server->public_key_pem === null || ! Es256::verify($record->serverPayload, $record->serverSignature, $server->public_key_pem)) {
            return ['tx' => $tx, 'status' => 'rejected', 'code' => 'invalid_server_signature'];
        }
        /** @var PosDevice|null $device */
        $device = PosDevice::query()->where('uuid', $d['device'])->where('event_id', $event->id)->first();
        if ($device === null || $device->local_server_id !== $server->id || $device->public_key_pem === null) {
            return ['tx' => $tx, 'status' => 'rejected', 'code' => 'unknown_device'];
        }
        /** @var Terminal $terminal */
        $terminal = Terminal::query()->findOrFail($device->terminal_id);
        if ($terminal->uuid !== $d['terminal']) {
            return ['tx' => $tx, 'status' => 'rejected', 'code' => 'terminal_mismatch'];
        }
        if (! Es256::verify($record->devicePayload, $record->deviceSignature, $device->public_key_pem)) {
            return ['tx' => $tx, 'status' => 'rejected', 'code' => 'invalid_device_signature'];
        }
        /** @var WalletReservation|null $reservation */
        $reservation = WalletReservation::query()->where('uuid', $s['allocation'])->first();
        /** @var Wallet|null $wallet */
        $wallet = $reservation !== null ? Wallet::query()->find($reservation->wallet_id) : null;
        if ($reservation === null || $wallet === null || $reservation->local_server_id !== $server->id || $wallet->uuid !== $s['wallet']) {
            return ['tx' => $tx, 'status' => 'rejected', 'code' => 'allocation_mismatch'];
        }

        // The cashier: the staff member the local server let sign in on this device. Recorded on
        // the sale when (still) allowed on the terminal; otherwise flagged for review, never a
        // reason to refuse money that was already authorized against a reserved allocation.
        $staffUser = null;
        $staffFlag = null;
        if (! isset($d['staff'])) {
            $staffFlag = 'staff_missing';
        } else {
            $staffUser = User::query()->where('uuid', $d['staff'])
                ->whereIn('id', Membership::query()->where('organization_id', $server->organization_id)->select('user_id'))->first();
            if ($staffUser === null || ! $this->access->memberMayUseTerminal($staffUser, $terminal)) {
                $staffUser = null;
                $staffFlag = 'staff_not_allowed';
            }
        }

        // Prices are checked before the transaction (read-only); stock price rows never change.
        $cart = BookOfflineSale::priceLines($terminal, $d['lines'], $record->authorizedAt, $policy->max_offline_minutes + 60);

        try {
            return DB::transaction(function () use ($server, $policy, $batchUuid, $record, $tx, $d, $s, $device, $terminal, $reservation, $wallet, $cart, $staffUser, $staffFlag): array {
                /** @var LocalServer $lockedServer */
                $lockedServer = LocalServer::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();
                if ($s['seq'] <= $lockedServer->last_server_seq) {
                    return ['tx' => $tx, 'status' => 'rejected', 'code' => 'server_seq_replayed'];
                }
                /** @var Wallet $lockedWallet */
                $lockedWallet = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();
                /** @var WalletReservation $lockedReservation */
                $lockedReservation = WalletReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                /** @var PosDevice $lockedDevice */
                $lockedDevice = PosDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();

                $flags = [];
                if ($s['seq'] !== $lockedServer->last_server_seq + 1) {
                    $flags[] = 'server_chain_gap';
                } elseif ($s['prev'] !== ($lockedServer->last_record_hash ?? Protocol::GENESIS)) {
                    $flags[] = 'server_chain_break';
                }
                if ($d['seq'] <= $lockedDevice->last_device_seq) {
                    $flags[] = 'device_sequence_reused';
                } elseif ($d['seq'] !== $lockedDevice->last_device_seq + 1) {
                    $flags[] = 'device_sequence_gap';
                } elseif ($d['prev'] !== ($lockedDevice->last_record_hash ?? Protocol::GENESIS)) {
                    $flags[] = 'device_chain_break';
                }
                if (abs($record->authorizedAt->diffInSeconds($record->requestedAt)) > $policy->clock_skew_seconds) {
                    $flags[] = 'clock_skew';
                }
                if ($record->authorizedAt->greaterThan(now()->addMinutes(5))) {
                    $flags[] = 'future_timestamp';
                }
                if ($staffFlag !== null) {
                    $flags[] = $staffFlag;
                }

                $conflict = match (true) {
                    $lockedDevice->revoked_at !== null && $lockedDevice->revoked_at->lessThanOrEqualTo($record->authorizedAt) => 'device_revoked',
                    $lockedReservation->status !== WalletReservation::ACTIVE => 'allocation_closed',
                    $record->authorizedAt->greaterThan($lockedReservation->expires_at) => 'allocation_expired',
                    $d['currency'] !== $lockedWallet->currency => 'currency_mismatch',
                    isset($cart['error']) => $cart['error'],
                    $cart['amount'] !== $d['amount'] => 'amount_mismatch',
                    ! $this->qrValid($d['qr'], $lockedWallet, $record->authorizedAt->getTimestamp()) => 'invalid_qr',
                    $lockedReservation->remaining() < $d['amount'] => 'allocation_exceeded',
                    default => null,
                };

                $saleUuid = null;
                $saleId = null;
                if ($conflict === null) {
                    /** @var array{lines: list<array<string, mixed>>, amount: int, net: int, vat: int, deposit: int} $cart */
                    $sale = ($this->book)($tx, $lockedWallet, $terminal, $cart, $record->authorizedAt, true, 'local_server', $server->uuid, $staffUser?->id);
                    $saleUuid = $sale->uuid;
                    $saleId = $sale->id;
                    $lockedReservation->forceFill([
                        'consumed_amount' => $lockedReservation->consumed_amount + $d['amount'],
                        'transaction_count' => $lockedReservation->transaction_count + 1,
                    ])->save();
                }

                OfflineTransaction::query()->create([
                    'uuid' => $tx,
                    'event_id' => $lockedServer->event_id,
                    'local_server_id' => $lockedServer->id,
                    'pos_device_id' => $lockedDevice->id,
                    'terminal_id' => $terminal->id,
                    'wallet_id' => $lockedWallet->id,
                    'wallet_reservation_id' => $lockedReservation->id,
                    'sale_id' => $saleId,
                    'batch_uuid' => $batchUuid,
                    'device_seq' => $d['seq'],
                    'server_seq' => $s['seq'],
                    'amount' => $d['amount'],
                    'status' => $conflict === null ? OfflineTransaction::ACCEPTED : OfflineTransaction::CONFLICT,
                    'conflict_code' => $conflict,
                    'flags' => $flags === [] ? null : $flags,
                    'record_hash' => $record->recordHash(),
                    'device_payload' => $record->devicePayload,
                    'device_signature' => $record->deviceSignature,
                    'server_payload' => $record->serverPayload,
                    'server_signature' => $record->serverSignature,
                    'authorized_at' => $record->authorizedAt,
                ]);

                $lockedServer->forceFill(['last_server_seq' => $s['seq'], 'last_record_hash' => $record->recordHash()])->save();
                if ($d['seq'] > $lockedDevice->last_device_seq) {
                    $lockedDevice->forceFill(['last_device_seq' => $d['seq'], 'last_record_hash' => $record->requestHash(), 'last_seen_at' => now()])->save();
                }

                return array_filter([
                    'tx' => $tx,
                    'status' => $conflict === null ? 'accepted' : 'conflict',
                    'code' => $conflict,
                    'flags' => $flags === [] ? null : $flags,
                    'sale' => $saleUuid,
                    'server_seq' => $s['seq'],
                ], fn ($v) => $v !== null);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // The same tx was stored by a concurrent request: report it like a duplicate.
            $stored = OfflineTransaction::query()->where('uuid', $tx)->first();

            return $stored !== null && $stored->record_hash === $record->recordHash()
                ? ['tx' => $tx, 'status' => 'duplicate', 'result' => $stored->status, 'code' => $stored->conflict_code, 'server_seq' => $stored->server_seq]
                : ['tx' => $tx, 'status' => 'rejected', 'code' => 'tx_reused'];
        }
    }

    private function qrValid(string $code, Wallet $wallet, int $at): bool
    {
        $parsed = QrCode::parse($code);
        if ($parsed === null) {
            return false;
        }
        /** @var WalletMedium|null $medium */
        $medium = WalletMedium::query()->where('wallet_id', $wallet->id)->where('uuid', $parsed['medium'])->where('type', WalletMedium::TYPE_QR)->first();
        if ($medium === null || $medium->secret_encrypted === null) {
            return false;
        }
        // A medium blocked or replaced after the payment does not invalidate the payment.
        $closedAt = $medium->blocked_at ?? $medium->replaced_at;
        if (! $medium->isActive() && ($closedAt === null || $closedAt->getTimestamp() <= $at)) {
            return false;
        }

        return QrCode::verify($code, $medium->uuid, $medium->secret_encrypted, $at);
    }
}
