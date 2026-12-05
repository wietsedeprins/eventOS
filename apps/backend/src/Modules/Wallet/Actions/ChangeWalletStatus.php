<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Wallet\Enums\WalletStatus;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Block or unblock a wallet. A blocked wallet refuses purchases, new top-ups, offline
 * reservations and payout refunds; its balance is untouched (nothing is booked). A payment
 * the visitor already made is still credited when the provider confirms it.
 */
final class ChangeWalletStatus
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function block(Wallet $wallet, string $reason, User $user): Wallet
    {
        return $this->change($wallet, WalletStatus::Blocked, $reason, $user);
    }

    public function unblock(Wallet $wallet, User $user): Wallet
    {
        return $this->change($wallet, WalletStatus::Active, null, $user);
    }

    private function change(Wallet $wallet, WalletStatus $to, ?string $reason, User $user): Wallet
    {
        [$wallet, $from] = DB::transaction(function () use ($wallet, $to, $reason): array {
            /** @var Wallet $locked */
            $locked = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if ($from === WalletStatus::Closed) {
                throw new DomainRuleViolation('wallet_closed', 'Een afgesloten wallet kan niet meer gewijzigd worden.');
            }
            if ($from !== $to) {
                $locked->forceFill(['status' => $to, 'blocked_reason' => $reason])->save();
            }

            return [$locked, $from];
        });

        if ($from !== $to) {
            $this->audit->record($to === WalletStatus::Blocked ? 'wallet.blocked' : 'wallet.unblocked', $wallet, ['reason' => $reason], null, $user);
        }

        return $wallet;
    }
}
