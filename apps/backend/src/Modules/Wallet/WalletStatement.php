<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet;

use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Transaction history of a wallet from the append-only wallet_ledger: one line per journal
 * entry that touched the wallet, with the net change of available and reserved credit and
 * the available balance after the entry. Newest first, cursor-paginated on the entry uuid.
 */
final class WalletStatement
{
    /** @return array{data: list<array<string, mixed>>, meta: array{next_before: string|null}} */
    public function page(Wallet $wallet, ?string $before, int $limit): array
    {
        $beforeId = $before !== null ? JournalEntry::query()->where('uuid', $before)->value('id') : null;

        $entries = DB::table('wallet_ledger as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('wallet_accounts as a', 'a.id', '=', 'l.wallet_account_id')
            ->where('l.organization_id', $wallet->organization_id)
            ->where('l.wallet_id', $wallet->id)
            ->when($beforeId !== null, fn ($q) => $q->where('l.journal_entry_id', '<', $beforeId))
            ->groupBy('l.journal_entry_id', 'e.uuid', 'e.type', 'e.description', 'e.occurred_at', 'e.reverses_entry_id')
            ->orderByDesc('l.journal_entry_id')
            ->select('l.journal_entry_id', 'e.uuid', 'e.type', 'e.description', 'e.occurred_at', 'e.reverses_entry_id')
            ->selectRaw("SUM(CASE WHEN a.type = 'available' THEN l.amount ELSE 0 END) AS available_change")
            ->selectRaw("SUM(CASE WHEN a.type = 'offline_reserved' THEN l.amount ELSE 0 END) AS reserved_change")
            ->selectRaw("MAX(CASE WHEN a.type = 'available' THEN l.id END) AS last_available_line")
            ->limit($limit + 1)
            ->get();

        $hasMore = $entries->count() > $limit;
        $entries = $entries->take($limit);

        // Available balance after each entry: from the last available line of that entry, or
        // carried from the next older entry when the entry did not touch available credit.
        $lineBalances = DB::table('wallet_ledger')->whereIn('id', $entries->pluck('last_available_line')->filter())->pluck('balance_after', 'id');
        $reversed = JournalEntry::query()->whereIn('id', $entries->pluck('reverses_entry_id')->filter())->pluck('uuid', 'id');

        $data = [];
        foreach ($entries as $row) {
            $data[] = [
                'id' => $row->uuid,
                'type' => $row->type,
                'description' => $row->description,
                'occurred_at' => Carbon::parse($row->occurred_at, 'UTC')->toIso8601ZuluString('millisecond'),
                'available_change' => (int) $row->available_change,
                'reserved_change' => (int) $row->reserved_change,
                'available_after' => $row->last_available_line !== null ? (int) $lineBalances[$row->last_available_line] : $this->availableBefore($wallet, (int) $row->journal_entry_id),
                'reverses' => $row->reverses_entry_id !== null ? ($reversed[$row->reverses_entry_id] ?? null) : null,
                'currency' => $wallet->currency,
            ];
        }

        return ['data' => $data, 'meta' => ['next_before' => $hasMore ? end($data)['id'] : null]];
    }

    private function availableBefore(Wallet $wallet, int $entryId): int
    {
        return (int) DB::table('wallet_ledger as l')->join('wallet_accounts as a', 'a.id', '=', 'l.wallet_account_id')
            ->where('l.wallet_id', $wallet->id)->where('a.type', WalletAccount::AVAILABLE)->where('l.journal_entry_id', '<', $entryId)
            ->orderByDesc('l.id')->value('l.balance_after');
    }
}
