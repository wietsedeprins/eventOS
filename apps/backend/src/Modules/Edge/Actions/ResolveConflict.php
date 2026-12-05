<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Support\OfflineRecord;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\InsufficientFunds;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * An organizer decides on an offline payment the cloud could not book automatically.
 *
 *  accept    → book it anyway: from the allocation when it is still active and covers the
 *              amount, otherwise from the wallet's available credit (refused when too low);
 *  write_off → do not charge the wallet; the amount returns to the visitor when the
 *              allocation is settled (the organizer bears the loss).
 */
final class ResolveConflict
{
    public function __construct(
        private readonly BookOfflineSale $book,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(OfflineTransaction $transaction, string $action, ?string $note, User $user): OfflineTransaction
    {
        $result = DB::transaction(function () use ($transaction, $action, $note, $user): OfflineTransaction {
            /** @var Wallet $wallet */
            $wallet = Wallet::query()->whereKey($transaction->wallet_id)->lockForUpdate()->firstOrFail();
            /** @var WalletReservation $reservation */
            $reservation = WalletReservation::query()->whereKey($transaction->wallet_reservation_id)->lockForUpdate()->firstOrFail();
            /** @var OfflineTransaction $locked */
            $locked = OfflineTransaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== OfflineTransaction::CONFLICT) {
                throw new DomainRuleViolation('not_a_conflict', 'Deze offline betaling wacht niet op een beslissing.');
            }

            if ($action === 'write_off') {
                $locked->forceFill(['status' => OfflineTransaction::WRITTEN_OFF, 'resolved_at' => now(), 'resolved_by_user_id' => $user->id, 'resolution_note' => $note])->save();

                return $locked;
            }

            $record = OfflineRecord::parse($locked->only(['device_payload', 'device_signature', 'server_payload', 'server_signature']));
            /** @var OfflineRecord $record */
            /** @var Terminal $terminal */
            $terminal = Terminal::query()->findOrFail($locked->terminal_id);
            $cart = BookOfflineSale::priceLines($terminal, $record->device['lines'], $record->authorizedAt, 60 * 24 * 365);
            if (isset($cart['error'])) {
                throw new DomainRuleViolation('cannot_book', 'De producten of prijzen van deze betaling bestaan niet (meer); enkel afschrijven is mogelijk.', 422);
            }
            /** @var array{lines: list<array<string, mixed>>, amount: int, net: int, vat: int, deposit: int} $cart */
            $fromAllocation = $reservation->status === WalletReservation::ACTIVE && $reservation->remaining() >= $cart['amount'];
            if (! $fromAllocation) {
                $available = (int) WalletAccount::query()->where('wallet_id', $wallet->id)->where('type', WalletAccount::AVAILABLE)->value('balance');
                if ($available < $cart['amount']) {
                    throw new InsufficientFunds;
                }
            }
            $sale = ($this->book)($locked->uuid, $wallet, $terminal, $cart, $record->authorizedAt, $fromAllocation, 'user', $user->uuid, $user->id);
            if ($fromAllocation) {
                $reservation->forceFill(['consumed_amount' => $reservation->consumed_amount + $cart['amount'], 'transaction_count' => $reservation->transaction_count + 1])->save();
            }
            $locked->forceFill(['status' => OfflineTransaction::ACCEPTED, 'sale_id' => $sale->id, 'resolved_at' => now(), 'resolved_by_user_id' => $user->id, 'resolution_note' => $note])->save();

            return $locked;
        }, 3);

        $this->audit->record('offline_transaction.'.($action === 'write_off' ? 'written_off' : 'accepted'), null, [
            'tx' => $result->uuid, 'amount' => $result->amount, 'conflict' => $result->conflict_code, 'note' => $note,
        ], null, $user);

        return $result;
    }
}
