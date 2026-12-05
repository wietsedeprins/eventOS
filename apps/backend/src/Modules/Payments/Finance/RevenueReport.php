<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Finance;

use EventOS\Modules\Edge\Actions\BuildSyncStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Payments\Models\FinancialDiscrepancy;
use EventOS\Modules\Payments\Models\FinancialReconciliation;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Revenue and reconciliation report (Sprint 8), in integer cents. Read-only.
 *
 * Sales figures come from the sales table (gross incl. VAT and deposits; a void or refund is in
 * refunded), net revenue excl. VAT and deposits from the ledger (4000). Every query filters on
 * the organization explicitly as well as on the event.
 *
 *  revenue per event · per point of sale · per terminal · online vs offline sales ·
 *  top-ups · refunds · open offline allocations · reconciliation differences
 */
final class RevenueReport
{
    public function __construct(
        private readonly FinanceReport $finance,
        private readonly BuildSyncStatus $sync,
    ) {}

    /** @return array<string, mixed> */
    public function forEvent(Event $event): array
    {
        $org = $event->organization_id;
        $balances = $this->finance->accountBalances($event);
        $sales = fn () => DB::table('sales as s')->where('s.organization_id', $org)->where('s.event_id', $event->id);
        $sums = 'COUNT(*) AS count, COALESCE(SUM(s.amount),0) AS gross, COALESCE(SUM(s.refunded_amount),0) AS refunded, COALESCE(SUM(s.vat_amount),0) AS vat, COALESCE(SUM(s.deposit_amount),0) AS deposits, '
            ."COALESCE(SUM(CASE WHEN s.channel = 'online' THEN s.amount - s.refunded_amount ELSE 0 END),0) AS online_net, "
            ."COALESCE(SUM(CASE WHEN s.channel = 'offline' THEN s.amount - s.refunded_amount ELSE 0 END),0) AS offline_net";

        $total = $sales()->selectRaw($sums)->first();
        $byChannel = $sales()->groupBy('s.channel')->selectRaw('s.channel, COUNT(*) AS count, SUM(s.amount) AS gross, SUM(s.refunded_amount) AS refunded')->get()->keyBy('channel');
        $channel = fn (string $c) => [
            'count' => (int) ($byChannel->get($c)->count ?? 0),
            'gross' => (int) ($byChannel->get($c)->gross ?? 0),
            'refunded' => (int) ($byChannel->get($c)->refunded ?? 0),
            'net' => (int) ($byChannel->get($c)->gross ?? 0) - (int) ($byChannel->get($c)->refunded ?? 0),
        ];

        $byPointOfSale = $sales()->join('points_of_sale as p', 'p.id', '=', 's.point_of_sale_id')
            ->groupBy('p.uuid', 'p.name', 'p.type')->orderBy('p.name')
            ->selectRaw('p.uuid AS id, p.name, p.type, '.$sums)->get()
            ->map(fn ($r) => ['point_of_sale' => $r->id, 'name' => $r->name, 'type' => $r->type] + self::row($r))->values();

        $byTerminal = $sales()->join('terminals as t', 't.id', '=', 's.terminal_id')->join('points_of_sale as p', 'p.id', '=', 's.point_of_sale_id')
            ->groupBy('t.uuid', 't.name', 'p.uuid', 'p.name')->orderBy('p.name')->orderBy('t.name')
            ->selectRaw('t.uuid AS id, t.name, p.uuid AS pos_id, p.name AS pos_name, '.$sums)->get()
            ->map(fn ($r) => ['terminal' => $r->id, 'name' => $r->name, 'point_of_sale' => ['id' => $r->pos_id, 'name' => $r->pos_name]] + self::row($r))->values();

        $wallets = DB::table('wallets')->where('organization_id', $org)->where('event_id', $event->id)->select('id');
        $topups = DB::table('topups')->where('organization_id', $org)->whereIn('wallet_id', $wallets)->where('status', 'succeeded')
            ->groupBy('channel')->selectRaw('channel, COUNT(*) AS count, SUM(amount) AS amount')->get();
        $refunds = DB::table('refunds')->where('organization_id', $org)->whereIn('wallet_id', $wallets)
            ->groupBy('type', 'status')->selectRaw('type, status, COUNT(*) AS count, SUM(amount) AS amount')->get();

        $servers = DB::table('local_servers')->where('organization_id', $org)->where('event_id', $event->id);
        $openAllocations = DB::table('wallet_reservations as r')
            ->join('local_servers as ls', 'ls.id', '=', 'r.local_server_id')
            ->join('wallets as w', 'w.id', '=', 'r.wallet_id')
            ->where('r.organization_id', $org)->whereIn('r.local_server_id', (clone $servers)->select('id'))->where('r.status', 'active')
            ->orderBy('r.expires_at')
            ->get(['r.uuid', 'ls.uuid as server', 'ls.name as server_name', 'w.uuid as wallet', 'r.amount', 'r.consumed_amount', 'r.transaction_count', 'r.expires_at', 'r.recall_requested_at']);

        $sync = $this->sync->forEvent($event);
        $lastRun = FinancialReconciliation::query()->where('organization_id', $org)->orderByDesc('id')->first();
        $differences = FinancialDiscrepancy::query()->where('organization_id', $org)->where('status', FinancialDiscrepancy::OPEN)
            ->where(fn ($q) => $q->where('event_id', $event->id)->orWhereNull('event_id'))->orderBy('id')->limit(200)->get();

        return [
            'event' => ['id' => $event->uuid, 'name' => $event->name],
            'currency' => $event->currency,
            'generated_at' => now()->toIso8601ZuluString(),
            'revenue' => self::row($total) + [
                'net_revenue_excl_vat' => $balances[AccountCode::Revenue->value] ?? 0,
            ],
            'by_point_of_sale' => $byPointOfSale,
            'by_terminal' => $byTerminal,
            'sales_by_channel' => ['online' => $channel('online'), 'offline' => $channel('offline')],
            'topups' => [
                'by_channel' => $topups->mapWithKeys(fn ($r) => [$r->channel => ['count' => (int) $r->count, 'amount' => (int) $r->amount]]),
                'count' => (int) $topups->sum('count'),
                'total' => (int) $topups->sum('amount'),
            ],
            'refunds' => [
                'by_type' => $refunds->map(fn ($r) => ['type' => $r->type, 'status' => $r->status, 'count' => (int) $r->count, 'amount' => (int) $r->amount])->values(),
                'succeeded_total' => (int) $refunds->where('status', 'succeeded')->sum('amount'),
                'pending_total' => (int) $refunds->where('status', 'pending')->sum('amount'),
            ],
            'offline_allocations' => [
                'open_count' => $openAllocations->count(),
                'allocated' => (int) $openAllocations->sum('amount'),
                'consumed' => (int) $openAllocations->sum('consumed_amount'),
                'remaining' => (int) $openAllocations->sum(fn ($r) => $r->amount - $r->consumed_amount),
                'reserved_offline_ledger' => $balances[AccountCode::OfflineReserved->value] ?? 0,
                'open' => $openAllocations->map(fn ($r) => [
                    'allocation' => $r->uuid,
                    'local_server' => ['id' => $r->server, 'name' => $r->server_name],
                    'wallet' => $r->wallet,
                    'amount' => (int) $r->amount,
                    'consumed' => (int) $r->consumed_amount,
                    'remaining' => (int) $r->amount - (int) $r->consumed_amount,
                    'transactions' => (int) $r->transaction_count,
                    'expires_at' => $r->expires_at,
                    'recall_requested' => $r->recall_requested_at !== null,
                ])->values(),
            ],
            'reconciliation' => [
                'last_run' => $lastRun !== null ? [
                    'id' => $lastRun->uuid, 'status' => $lastRun->status, 'discrepancy_count' => $lastRun->discrepancy_count,
                    'completed_at' => $lastRun->completed_at?->toIso8601ZuluString(),
                ] : null,
                'open_differences' => $differences->count(),
                'differences' => $differences->map(fn (FinancialDiscrepancy $d) => self::discrepancy($d))->values(),
                'offline' => [
                    'sync_state' => $sync['state'],
                    'missing_records' => $sync['totals']['missing_records'],
                    'quarantined' => ['count' => $sync['totals']['open_quarantine'], 'amount' => $sync['totals']['open_quarantine_amount']],
                    'conflicts' => ['count' => $sync['totals']['open_conflicts'], 'amount' => $sync['totals']['open_conflict_amount']],
                    'open_reviews' => $sync['totals']['open_reviews'],
                ],
            ],
        ];
    }

    /** Revenue per event of the organization. @return array<string, mixed> */
    public function forOrganization(Organization $organization): array
    {
        $org = $organization->id;
        $sales = DB::table('sales as s')->where('s.organization_id', $org)->groupBy('s.event_id')
            ->selectRaw('s.event_id, COUNT(*) AS count, SUM(s.amount) AS gross, SUM(s.refunded_amount) AS refunded, SUM(s.vat_amount) AS vat, SUM(s.deposit_amount) AS deposits, '
                ."SUM(CASE WHEN s.channel = 'online' THEN s.amount - s.refunded_amount ELSE 0 END) AS online_net, "
                ."SUM(CASE WHEN s.channel = 'offline' THEN s.amount - s.refunded_amount ELSE 0 END) AS offline_net")
            ->get()->keyBy('event_id');
        $topups = DB::table('topups as t')->join('wallets as w', 'w.id', '=', 't.wallet_id')->where('t.organization_id', $org)->where('t.status', 'succeeded')
            ->groupBy('w.event_id')->selectRaw('w.event_id, SUM(t.amount) AS amount')->pluck('amount', 'event_id');
        $refunds = DB::table('refunds as f')->join('wallets as w', 'w.id', '=', 'f.wallet_id')->where('f.organization_id', $org)->where('f.status', 'succeeded')
            ->groupBy('w.event_id')->selectRaw('w.event_id, SUM(f.amount) AS amount')->pluck('amount', 'event_id');
        $allocations = DB::table('wallet_reservations as r')->join('local_servers as ls', 'ls.id', '=', 'r.local_server_id')
            ->where('r.organization_id', $org)->where('r.status', 'active')
            ->groupBy('ls.event_id')->selectRaw('ls.event_id, COUNT(*) AS n, SUM(r.amount - r.consumed_amount) AS remaining')->get()->keyBy('event_id');
        $differences = DB::table('financial_discrepancies')->where('organization_id', $org)->where('status', 'open')
            ->groupBy('event_id')->selectRaw('event_id, COUNT(*) AS n')->pluck('n', 'event_id');

        $events = Event::query()->where('organization_id', $org)->orderBy('starts_at')->get();
        $rows = $events->map(function (Event $e) use ($sales, $topups, $refunds, $allocations, $differences): array {
            $s = $sales->get($e->id);
            $balances = $this->finance->accountBalances($e);

            return [
                'event' => ['id' => $e->uuid, 'name' => $e->name, 'status' => $e->status instanceof \BackedEnum ? $e->status->value : $e->status],
                'currency' => $e->currency,
                'sales' => $s !== null ? self::row($s) : self::row(null),
                'net_revenue_excl_vat' => $balances[AccountCode::Revenue->value] ?? 0,
                'topups' => (int) ($topups[$e->id] ?? 0),
                'refunds' => (int) ($refunds[$e->id] ?? 0),
                'open_offline_allocations' => ['count' => (int) ($allocations->get($e->id)->n ?? 0), 'remaining' => (int) ($allocations->get($e->id)->remaining ?? 0)],
                'open_differences' => (int) ($differences[$e->id] ?? 0),
            ];
        })->values();

        return [
            'organization' => $organization->uuid,
            'generated_at' => now()->toIso8601ZuluString(),
            'events' => $rows,
            'open_differences_without_event' => DB::table('financial_discrepancies')->where('organization_id', $org)->where('status', 'open')->whereNull('event_id')->count(),
        ];
    }

    /** @return array<string, mixed> */
    public static function discrepancy(FinancialDiscrepancy $d): array
    {
        return [
            'id' => $d->uuid,
            'check' => $d->check_code,
            'reference' => $d->reference,
            'expected' => $d->expected,
            'actual' => $d->actual,
            'difference' => $d->difference,
            'note' => $d->note,
            'status' => $d->status,
            'occurrences' => $d->occurrences,
            'first_detected_at' => $d->first_detected_at->toIso8601ZuluString(),
            'last_detected_at' => $d->last_detected_at->toIso8601ZuluString(),
            'still_detected' => $d->cleared_at === null,
            'resolution' => $d->resolution,
            'correction_reference' => $d->correction_reference,
            'resolved_at' => $d->resolved_at?->toIso8601ZuluString(),
            'resolution_note' => $d->resolution_note,
        ];
    }

    /** @return array<string, int> */
    private static function row(?object $r): array
    {
        $gross = (int) ($r->gross ?? 0);
        $refunded = (int) ($r->refunded ?? 0);

        return [
            'count' => (int) ($r->count ?? 0),
            'gross' => $gross,
            'refunded' => $refunded,
            'net' => $gross - $refunded,
            'vat' => (int) ($r->vat ?? 0),
            'deposits' => (int) ($r->deposits ?? 0),
            'online_net' => (int) ($r->online_net ?? 0),
            'offline_net' => (int) ($r->offline_net ?? 0),
        ];
    }
}
