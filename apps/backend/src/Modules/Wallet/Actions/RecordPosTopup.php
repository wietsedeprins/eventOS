<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Wallet\Enums\TopupStatus;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Top-up at a cash register: cash (D 1200) or card on the POS terminal (D 1110), C 2100.W.
 * The money is received on the spot, so the top-up is booked immediately. Idempotent.
 */
final class RecordPosTopup
{
    public const CHANNELS = ['pos_cash' => AccountCode::Cash, 'pos_card' => AccountCode::PspTerminalClearing];

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{topup: Topup, created: bool} */
    public function __invoke(Wallet $wallet, int $amount, string $channel, string $idempotencyKey, User $user): array
    {
        $debit = self::CHANNELS[$channel] ?? throw new DomainRuleViolation('invalid_channel', 'Onbekend opwaardeerkanaal.', 422);

        $result = DB::transaction(function () use ($wallet, $amount, $channel, $debit, $idempotencyKey, $user): array {
            /** @var Wallet $locked */
            $locked = Wallet::query()->with('event')->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $existing = Topup::query()->where('wallet_id', $locked->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ($existing->amount !== $amount || $existing->channel !== $channel) {
                    throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een andere opwaardering.', 422);
                }

                return ['topup' => $existing, 'created' => false];
            }
            if (! $locked->isActive()) {
                throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
            }

            $topup = new Topup([
                'wallet_id' => $locked->id,
                'channel' => $channel,
                'amount' => $amount,
                'currency' => $locked->currency,
                'status' => TopupStatus::Succeeded,
                'idempotency_key' => $idempotencyKey,
                'created_by_user_id' => $user->id,
            ]);
            $topup->uuid = $topup->newUniqueId();

            $entry = $this->ledger->post(
                (new JournalEntryDraft($locked->event, 'topup', 'topup', $topup->uuid, $channel === 'pos_cash' ? 'Opwaardering kassa (cash)' : 'Opwaardering kassa (kaart)'))
                    ->debit($debit, $amount)
                    ->credit(AccountCode::WalletCredit, $amount, $locked)
                    ->by('user', $user->uuid)
            );
            $topup->journal_entry_id = $entry->id;
            $topup->save();

            return ['topup' => $topup, 'created' => true];
        }, 3);

        if ($result['created']) {
            $this->audit->record('topup.pos', $result['topup'], ['wallet' => $wallet->uuid, 'amount' => $amount, 'channel' => $channel], null, $user);
        }

        return $result;
    }
}
