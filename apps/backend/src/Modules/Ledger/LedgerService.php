<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger;

use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Ledger\Models\LedgerAccount;
use EventOS\Modules\Ledger\Models\LedgerPosting;
use EventOS\Modules\Wallet\Models\WalletBalance;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The only write path into the ledger (docs/FINANCIAL-ARCHITECTURE.md).
 *
 * - Every entry is balanced (sum of debits == sum of credits, per currency).
 * - Entries are idempotent on (source_type, source_uuid): posting the same source twice
 *   returns the existing entry instead of booking it again.
 * - Entries of one organization form a SHA-256 hash chain (tamper evidence).
 * - The wallet balance projection is updated in the same transaction; a wallet account
 *   can never go negative.
 */
final class LedgerService
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function post(JournalEntryDraft $draft): JournalEntry
    {
        $organizationId = $this->tenant->id();
        $event = $draft->event;

        if ($event->organization_id !== $organizationId) {
            throw new LogicException('The event does not belong to the current tenant.');
        }

        $this->assertBalanced($draft, $event->currency);

        $existing = JournalEntry::query()
            ->where('source_type', $draft->sourceType)
            ->where('source_uuid', $draft->sourceUuid)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(fn () => $this->write($draft, $organizationId));
        } catch (QueryException $e) {
            // A concurrent request booked the same source first: idempotent result.
            $existing = JournalEntry::query()
                ->where('source_type', $draft->sourceType)
                ->where('source_uuid', $draft->sourceUuid)
                ->first();

            return $existing ?? throw $e;
        }
    }

    /** Balance of one ledger account, recomputed from the postings (source of truth). */
    public function accountBalance(LedgerAccount $account): int
    {
        $sums = LedgerPosting::query()
            ->where('ledger_account_id', $account->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'D' THEN amount ELSE 0 END), 0) AS debit")
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'C' THEN amount ELSE 0 END), 0) AS credit")
            ->first();

        $debit = (int) $sums?->getAttribute('debit');
        $credit = (int) $sums?->getAttribute('credit');

        return $account->code->normalSide() === 'D' ? $debit - $credit : $credit - $debit;
    }

    /** Recompute the hash chain of the current organization; returns false if anything was altered. */
    public function verifyChain(): bool
    {
        $previous = null;
        $ok = true;

        JournalEntry::query()->with('postings')->orderBy('id')->chunk(500, function ($entries) use (&$previous, &$ok): bool {
            foreach ($entries as $entry) {
                if ($entry->prev_hash !== $previous || $entry->hash !== $this->hash($entry, $entry->postings->all())) {
                    $ok = false;

                    return false;
                }
                $previous = $entry->hash;
            }

            return true;
        });

        return $ok;
    }

    private function write(JournalEntryDraft $draft, int $organizationId): JournalEntry
    {
        // Serialize writers of one organization on the chain head (row lock).
        DB::table('ledger_chain_heads')->insertOrIgnore([
            'organization_id' => $organizationId, 'last_journal_entry_id' => null, 'hash' => null, 'updated_at' => now(),
        ]);
        $head = DB::table('ledger_chain_heads')->where('organization_id', $organizationId)->lockForUpdate()->first();

        $entry = new JournalEntry([
            'organization_id' => $organizationId,
            'event_id' => $draft->event->id,
            'type' => $draft->type,
            'description' => $draft->description,
            'source_type' => $draft->sourceType,
            'source_uuid' => $draft->sourceUuid,
            'occurred_at' => Carbon::instance($draft->occurredAt ?? now()),
            'prev_hash' => $head?->hash,
            'hash' => str_repeat('0', 64),
        ]);
        $entry->uuid = $entry->newUniqueId();

        $postings = [];
        foreach ($draft->postings as $line) {
            $account = $this->account($draft, $line['code'], $line['wallet']?->id);
            $postings[] = new LedgerPosting([
                'ledger_account_id' => $account->id,
                'direction' => $line['direction'],
                'amount' => $line['amount'],
                'currency' => $draft->event->currency,
            ]);
            $postings[count($postings) - 1]->setRelation('account', $account);
        }

        // The hash is computed before insert: the append-only trigger forbids UPDATE afterwards.
        $entry->hash = $this->hash($entry, $postings);
        $entry->save();

        foreach ($postings as $posting) {
            $posting->journal_entry_id = $entry->id;
            $posting->save();
            $this->project($posting, $entry);
        }

        DB::table('ledger_chain_heads')->where('organization_id', $organizationId)->update([
            'last_journal_entry_id' => $entry->id, 'hash' => $entry->hash, 'updated_at' => now(),
        ]);

        return $entry->setRelation('postings', collect($postings));
    }

    private function account(JournalEntryDraft $draft, AccountCode $code, ?int $walletId): LedgerAccount
    {
        if ($code->isWalletAccount() !== ($walletId !== null)) {
            throw new InvalidArgumentException("Account {$code->value} ".($code->isWalletAccount() ? 'needs' : 'cannot have').' a wallet.');
        }

        $key = LedgerAccount::scopeKey($draft->event->id, $code, $walletId);

        return LedgerAccount::query()->where('scope_key', $key)->first()
            ?? LedgerAccount::query()->create([
                'event_id' => $draft->event->id,
                'code' => $code,
                'wallet_id' => $walletId,
                'type' => $code->type(),
                'normal_side' => $code->normalSide(),
                'currency' => $draft->event->currency,
                'scope_key' => $key,
            ]);
    }

    /** Update the wallet balance projection; refuses to let a wallet account go negative. */
    private function project(LedgerPosting $posting, JournalEntry $entry): void
    {
        /** @var LedgerAccount $account */
        $account = $posting->getRelation('account');
        if (! $account->code->isWalletAccount()) {
            return;
        }

        $column = $account->code === AccountCode::WalletCredit ? 'balance' : 'pending_offline';
        // Liability account: a credit increases what the visitor owns.
        $delta = $posting->direction === 'C' ? $posting->amount : -$posting->amount;

        $balance = WalletBalance::query()->whereKey($account->wallet_id)->lockForUpdate()->first()
            ?? WalletBalance::query()->create(['wallet_id' => $account->wallet_id, 'organization_id' => $entry->organization_id]);

        $new = $balance->{$column} + $delta;
        if ($new < 0) {
            throw new InsufficientFunds;
        }

        $balance->forceFill([
            $column => $new,
            'last_journal_entry_id' => $entry->id,
            'version' => $balance->version + 1,
            'updated_at' => now(),
        ])->save();
    }

    private function assertBalanced(JournalEntryDraft $draft, string $currency): void
    {
        if (count($draft->postings) < 2) {
            throw new InvalidArgumentException('A journal entry needs at least two postings.');
        }

        $debit = 0;
        $credit = 0;
        foreach ($draft->postings as $line) {
            if ($line['amount'] <= 0) {
                throw new InvalidArgumentException('Posting amounts must be positive.');
            }
            if ($line['wallet'] !== null && $line['wallet']->event_id !== $draft->event->id) {
                throw new LogicException('Wallet does not belong to the event of the entry.');
            }
            $line['direction'] === 'D' ? $debit += $line['amount'] : $credit += $line['amount'];
        }

        if ($debit !== $credit) {
            throw new UnbalancedEntry("Debits ({$debit}) and credits ({$credit}) differ in {$currency}.");
        }
    }

    /** @param  list<LedgerPosting>  $postings */
    private function hash(JournalEntry $entry, array $postings): string
    {
        $lines = array_map(fn (LedgerPosting $p): string => implode('|', [
            $p->ledger_account_id, $p->direction, $p->amount, $p->currency,
        ]), $postings);
        sort($lines);

        return hash('sha256', implode("\n", [
            $entry->prev_hash ?? '',
            $entry->uuid,
            $entry->organization_id,
            $entry->event_id,
            $entry->type,
            $entry->source_type,
            $entry->source_uuid,
            Carbon::parse($entry->occurred_at)->utc()->format('Y-m-d\TH:i:s.uP'),
            ...$lines,
        ]));
    }
}
