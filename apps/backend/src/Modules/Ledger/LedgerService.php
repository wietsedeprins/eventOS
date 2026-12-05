<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Ledger\Models\LedgerAccount;
use EventOS\Modules\Ledger\Models\LedgerPosting;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Modules\Wallet\Models\WalletLedgerLine;
use EventOS\Shared\Tenancy\TenantContext;
use EventOS\Shared\Tenancy\TenantScope;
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
 * - The wallet projections (wallet_accounts + the append-only wallet_ledger) are updated in
 *   the same transaction under a row lock; a wallet account can never go negative.
 * - Nothing is ever updated or deleted: a correction is a counter-entry (reverse()).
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

    /**
     * Counter-entry (tegenboeking) for an earlier entry: the same postings with debit and
     * credit swapped, linked through reverses_entry_id. An entry can be reversed only once
     * (unique index); the reversal is itself idempotent on its source.
     */
    public function reverse(JournalEntry $original, string $sourceType, string $sourceUuid, string $reason, ?string $actorType = null, ?string $actorUuid = null): JournalEntry
    {
        if ($original->organization_id !== $this->tenant->id()) {
            throw new LogicException('The entry does not belong to the current tenant.');
        }

        $existing = JournalEntry::query()->where('reverses_entry_id', $original->id)->first();
        if ($existing !== null) {
            if ($existing->source_type === $sourceType && $existing->source_uuid === $sourceUuid) {
                return $existing;
            }
            throw new AlreadyReversed;
        }

        $original->loadMissing('postings.account');
        $event = Event::query()->withoutGlobalScope(TenantScope::class)->findOrFail($original->event_id);
        $wallets = Wallet::query()->whereIn('id', $original->postings->pluck('account.wallet_id')->filter()->unique())->get()->keyBy('id');

        $draft = new JournalEntryDraft($event, 'reversal', $sourceType, $sourceUuid, $reason);
        $draft->reverses = $original;
        $draft->by($actorType ?? 'system', $actorUuid);
        foreach ($original->postings as $posting) {
            $wallet = $posting->account->wallet_id !== null ? $wallets[$posting->account->wallet_id] : null;
            $posting->direction === 'D'
                ? $draft->credit($posting->account->code, $posting->amount, $wallet)
                : $draft->debit($posting->account->code, $posting->amount, $wallet);
        }

        try {
            return $this->post($draft);
        } catch (QueryException $e) {
            // A concurrent reversal of the same entry from another source won the unique index.
            if (JournalEntry::query()->where('reverses_entry_id', $original->id)->exists()) {
                throw new AlreadyReversed;
            }
            throw $e;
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
        // Serialize writers of one organization on the chain head (row lock). Take the exclusive
        // lock FIRST: an INSERT IGNORE on an existing row takes a shared lock, and two writers
        // that both hold it and then ask for the exclusive lock deadlock (Sprint 11 load test).
        $head = DB::table('ledger_chain_heads')->where('organization_id', $organizationId)->lockForUpdate()->first();
        if ($head === null) {
            // Only the organization's very first entry creates the head.
            DB::table('ledger_chain_heads')->insertOrIgnore([
                'organization_id' => $organizationId, 'last_journal_entry_id' => null, 'hash' => null, 'updated_at' => now(),
            ]);
            $head = DB::table('ledger_chain_heads')->where('organization_id', $organizationId)->lockForUpdate()->first();
        }

        $entry = new JournalEntry([
            'organization_id' => $organizationId,
            'event_id' => $draft->event->id,
            'type' => $draft->type,
            'description' => $draft->description,
            'source_type' => $draft->sourceType,
            'source_uuid' => $draft->sourceUuid,
            'reverses_entry_id' => $draft->reverses?->id,
            'actor_type' => $draft->actorType,
            'actor_uuid' => $draft->actorUuid,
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

        // A locking (current) read: writers are serialized on the chain head, but a plain read
        // would use the transaction's older snapshot and miss an account another writer just
        // created, then fail on the unique key (Sprint 11 load test).
        return LedgerAccount::query()->where('scope_key', $key)->sharedLock()->first()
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

    /**
     * Update the wallet projections for a posting on a wallet account: the balance in
     * wallet_accounts (row lock, never below zero) and a line in the wallet_ledger.
     */
    private function project(LedgerPosting $posting, JournalEntry $entry): void
    {
        /** @var LedgerAccount $account */
        $account = $posting->getRelation('account');
        if (! $account->code->isWalletAccount()) {
            return;
        }

        $type = $account->code === AccountCode::WalletCredit ? WalletAccount::AVAILABLE : WalletAccount::OFFLINE_RESERVED;
        // Liability account: a credit increases what the visitor owns.
        $delta = $posting->direction === 'C' ? $posting->amount : -$posting->amount;

        // Exclusive lock first, create only when missing (see write(): no shared→exclusive upgrade).
        $find = fn () => WalletAccount::query()->where('wallet_id', $account->wallet_id)->where('type', $type)->lockForUpdate()->first();
        $walletAccount = $find();
        if ($walletAccount === null) {
            DB::table('wallet_accounts')->insertOrIgnore([
                'organization_id' => $entry->organization_id, 'wallet_id' => $account->wallet_id, 'type' => $type,
                'balance' => 0, 'version' => 0, 'updated_at' => now(),
            ]);
            $walletAccount = $find() ?? throw new LogicException('Wallet account could not be created.');
        }

        $new = $walletAccount->balance + $delta;
        if ($new < 0) {
            throw new InsufficientFunds;
        }

        $walletAccount->forceFill([
            'ledger_account_id' => $account->id,
            'balance' => $new,
            'version' => $walletAccount->version + 1,
            'last_journal_entry_id' => $entry->id,
            'updated_at' => now(),
        ])->save();

        WalletLedgerLine::query()->create([
            'wallet_id' => $account->wallet_id,
            'wallet_account_id' => $walletAccount->id,
            'journal_entry_id' => $entry->id,
            'ledger_posting_id' => $posting->id,
            'entry_type' => $entry->type,
            'amount' => $delta,
            'balance_after' => $new,
            'occurred_at' => $entry->occurred_at,
        ]);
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

        // Added in Sprint 4; only part of the hash when set, so older entries keep their hash.
        $extra = [];
        if ($entry->reverses_entry_id !== null) {
            $extra[] = 'reverses:'.$entry->reverses_entry_id;
        }
        if ($entry->actor_type !== null) {
            $extra[] = 'actor:'.$entry->actor_type.':'.($entry->actor_uuid ?? '');
        }

        return hash('sha256', implode("\n", [
            $entry->prev_hash ?? '',
            $entry->uuid,
            $entry->organization_id,
            $entry->event_id,
            $entry->type,
            $entry->source_type,
            $entry->source_uuid,
            Carbon::parse($entry->occurred_at)->utc()->format('Y-m-d\TH:i:s.uP'),
            ...$extra,
            ...$lines,
        ]));
    }
}
