<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Ledger\Models\LedgerAccount;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Transaction history of a wallet, read straight from the ledger: one line per journal
 * entry that touched the wallet, with the net effect on available and reserved credit.
 */
final class WalletTransactionController
{
    public function index(Request $request, Wallet $wallet): JsonResponse
    {
        $data = $request->validate([
            'before' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $limit = (int) ($data['limit'] ?? 50);

        $accounts = LedgerAccount::query()->where('wallet_id', $wallet->id)->pluck('code', 'id');
        if ($accounts->isEmpty()) {
            return response()->json(['data' => [], 'meta' => ['next_before' => null]]);
        }

        $beforeId = isset($data['before'])
            ? JournalEntry::query()->where('uuid', $data['before'])->value('id')
            : null;

        // Signed effect per entry and account: wallet accounts are liabilities, so C = +, D = -.
        $rows = DB::table('ledger_postings as p')
            ->join('journal_entries as e', 'e.id', '=', 'p.journal_entry_id')
            ->where('p.organization_id', $wallet->organization_id)
            ->whereIn('p.ledger_account_id', $accounts->keys())
            ->when($beforeId !== null, fn ($q) => $q->where('e.id', '<', $beforeId))
            ->groupBy('e.id', 'e.uuid', 'e.type', 'e.description', 'e.occurred_at', 'p.ledger_account_id')
            ->orderByDesc('e.id')
            ->select('e.id', 'e.uuid', 'e.type', 'e.description', 'e.occurred_at', 'p.ledger_account_id')
            ->selectRaw("SUM(CASE WHEN p.direction = 'C' THEN p.amount ELSE -p.amount END) AS delta")
            ->limit($limit * 2 + 2)
            ->get();

        $entries = [];
        foreach ($rows as $row) {
            $entries[$row->id] ??= [
                'id' => $row->uuid,
                'type' => $row->type,
                'description' => $row->description,
                'occurred_at' => Carbon::parse($row->occurred_at, 'UTC')->toIso8601ZuluString('millisecond'),
                'available_change' => 0,
                'reserved_change' => 0,
                'currency' => $wallet->currency,
            ];
            $code = $accounts[$row->ledger_account_id];
            $key = ($code instanceof AccountCode ? $code : AccountCode::from($code)) === AccountCode::WalletCredit ? 'available_change' : 'reserved_change';
            $entries[$row->id][$key] += (int) $row->delta;
        }

        $page = array_slice(array_values($entries), 0, $limit);
        $hasMore = count($entries) > $limit;

        return response()->json([
            'data' => $page,
            'meta' => ['next_before' => $hasMore ? end($page)['id'] : null],
        ]);
    }
}
