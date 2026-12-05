<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Models\SyncAnomaly;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Wallet\Models\WalletReservation;
use Illuminate\Support\Facades\DB;

/**
 * Synchronization status per local server (Sprint 8): how far the cloud is behind the local
 * server, which server_seq numbers are missing, what waits for a person, and the state of the
 * offline allocations.
 *
 * state (first that applies):
 *  revoked      the server was revoked;
 *  never_synced nothing received yet;
 *  behind       the local server reports a higher server_seq than the cloud holds;
 *  gaps         server_seq numbers below the head are missing (partial sync);
 *  attention    open quarantine, review entries or conflicts;
 *  in_sync      everything received and nothing open.
 */
final class BuildSyncStatus
{
    /** @return array<string, mixed> */
    public function forEvent(Event $event): array
    {
        $servers = LocalServer::query()->where('event_id', $event->id)->orderBy('name')->get();
        $rows = $servers->map(fn (LocalServer $s) => $this->forServer($s))->values();

        return [
            'event' => $event->uuid,
            'generated_at' => now()->toIso8601ZuluString(),
            'state' => $rows->every(fn ($r) => in_array($r['state'], ['in_sync', 'revoked', 'never_synced'], true)) ? 'in_sync' : 'attention',
            'servers' => $rows->all(),
            'totals' => [
                'missing_records' => $rows->sum(fn ($r) => array_sum(array_map(fn ($g) => $g['to'] - $g['from'] + 1, $r['gaps']))),
                'open_quarantine' => $rows->sum('open_quarantine.count'),
                'open_quarantine_amount' => $rows->sum('open_quarantine.amount'),
                'open_reviews' => $rows->sum('open_reviews'),
                'open_conflicts' => $rows->sum('open_conflicts.count'),
                'open_conflict_amount' => $rows->sum('open_conflicts.amount'),
                'unsettled_allocations' => $rows->sum('allocations.unsettled'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function forServer(LocalServer $server): array
    {
        $reported = is_array($server->last_status) ? $server->last_status : [];
        $localSeq = isset($reported['last_server_seq']) ? (int) $reported['last_server_seq'] : null;

        $gaps = $this->gaps($server);
        $quarantine = SyncAnomaly::query()->where('local_server_id', $server->id)->where('kind', SyncAnomaly::QUARANTINE)->where('status', SyncAnomaly::OPEN)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount')->first();
        $reviews = SyncAnomaly::query()->where('local_server_id', $server->id)->where('kind', SyncAnomaly::REVIEW)->where('status', SyncAnomaly::OPEN)->count();
        $conflicts = OfflineTransaction::query()->where('local_server_id', $server->id)->where('status', OfflineTransaction::CONFLICT)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount')->first();
        $tx = OfflineTransaction::query()->where('local_server_id', $server->id)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(late), 0) AS late')->first();
        $batches = DB::table('edge_sync_batches')->where('local_server_id', $server->id)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(record_count), 0) AS records, MAX(created_at) AS last_at')->first();
        $allocations = WalletReservation::query()->where('local_server_id', $server->id)
            ->groupBy('status')->selectRaw('status, COUNT(*) AS n, SUM(amount - consumed_amount) AS remaining')->get()->keyBy('status');

        $openQuarantine = (int) ($quarantine->n ?? 0);
        $openConflicts = (int) ($conflicts->n ?? 0);
        $state = match (true) {
            $server->status === LocalServer::REVOKED => 'revoked',
            $server->last_sync_at === null && $server->last_server_seq === 0 && $localSeq === null => 'never_synced',
            $localSeq !== null && $localSeq > $server->last_server_seq => 'behind',
            $gaps !== [] => 'gaps',
            $openQuarantine + $reviews + $openConflicts > 0 => 'attention',
            default => 'in_sync',
        };

        return [
            'server' => ['id' => $server->uuid, 'name' => $server->name, 'status' => $server->status],
            'state' => $state,
            'cloud_server_seq' => $server->last_server_seq,
            'local_server_seq' => $localSeq,
            'behind_by' => $localSeq !== null ? max(0, $localSeq - $server->last_server_seq) : null,
            'local_unsynced' => isset($reported['unsynced']) ? (int) $reported['unsynced'] : null,
            'local_reported_at' => $reported['reported_at'] ?? null,
            'last_seen_at' => $server->last_seen_at?->toIso8601String(),
            'last_sync_at' => $server->last_sync_at?->toIso8601String(),
            'gaps' => $gaps,
            'transactions' => ['count' => (int) ($tx->n ?? 0), 'late' => (int) ($tx->late ?? 0)],
            'batches' => ['count' => (int) ($batches->n ?? 0), 'records' => (int) ($batches->records ?? 0), 'last_at' => $batches->last_at ?? null],
            'open_quarantine' => ['count' => $openQuarantine, 'amount' => (int) ($quarantine->amount ?? 0)],
            'open_reviews' => $reviews,
            'open_conflicts' => ['count' => $openConflicts, 'amount' => (int) ($conflicts->amount ?? 0)],
            'allocations' => [
                'unsettled' => (int) ($allocations->get(WalletReservation::ACTIVE)->n ?? 0),
                'unsettled_remaining' => (int) ($allocations->get(WalletReservation::ACTIVE)->remaining ?? 0),
                'by_status' => $allocations->map(fn ($r) => (int) $r->n)->all(),
            ],
        ];
    }

    /**
     * Missing server_seq ranges below the cloud's head (at most 100), with the quarantined
     * records that claim a number inside each range.
     *
     * @return list<array{from: int, to: int, quarantined: list<string>}>
     */
    public function gaps(LocalServer $server): array
    {
        if ($server->last_server_seq === 0) {
            return [];
        }
        $ranges = [];
        $min = (int) OfflineTransaction::query()->where('local_server_id', $server->id)->min('server_seq');
        if ($min > 1) {
            $ranges[] = [1, $min - 1];
        }
        $starts = DB::table('offline_transactions as t')
            ->where('t.local_server_id', $server->id)
            ->where('t.server_seq', '<', $server->last_server_seq)
            ->whereNotExists(fn ($q) => $q->from('offline_transactions as n')->whereColumn('n.local_server_id', 't.local_server_id')->whereRaw('n.server_seq = t.server_seq + 1'))
            ->orderBy('t.server_seq')->limit(100)
            ->selectRaw('t.server_seq + 1 AS gap_from, (SELECT MIN(m.server_seq) FROM offline_transactions m WHERE m.local_server_id = t.local_server_id AND m.server_seq > t.server_seq) - 1 AS gap_to')
            ->get();
        foreach ($starts as $row) {
            $ranges[] = [(int) $row->gap_from, (int) $row->gap_to];
        }

        return array_map(fn (array $r) => [
            'from' => $r[0],
            'to' => $r[1],
            'quarantined' => SyncAnomaly::query()->where('local_server_id', $server->id)->where('kind', SyncAnomaly::QUARANTINE)
                ->where('status', SyncAnomaly::OPEN)->whereBetween('server_seq', $r)->orderBy('server_seq')->pluck('uuid')->all(),
        ], array_slice($ranges, 0, 100));
    }
}
