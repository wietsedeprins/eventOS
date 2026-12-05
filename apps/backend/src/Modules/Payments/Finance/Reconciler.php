<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Finance;

use EventOS\Modules\Edge\Actions\BuildSyncStatus;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Enums\WebhookStatus;
use EventOS\Modules\Payments\Models\FinancialReconciliation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reconciliation of the current organization: proves that every number agrees with the
 * ledger and that every payment is booked exactly once. Read-only apart from the stored
 * result; discrepancies are reported, never corrected automatically.
 *
 * Checks:
 *  1. ledger_balanced     every journal entry: debits = credits
 *  2. hash_chain          the entry hash chain is intact
 *  3. wallet_projection   wallet_accounts = ledger postings = wallet_ledger (sum and last running balance)
 *  4. payment_bookings    each succeeded payment intent booked once for its amount; no booking otherwise
 *  5. payments_review     intents flagged by the payment engine (late success, amount mismatch)
 *  6. refunds_payable     balance of 2300 = pending payout refunds
 *  7. psp_clearing        balance of 1100 = succeeded online payments − paid-out refunds
 *  8. sales               each sale's journal entry has its amount, its lines add up to it, its refunds
 *                         add up to refunded_amount (≤ amount)
 *  9. offline_allocations consumed of each local-server allocation = offline sales booked from it (D 2110), ≤ amount
 * 10. webhooks            failed webhook deliveries of the organization
 * 11. offline_sync        what local servers authorized but the cloud did not book (Sprint 8):
 *                         open quarantined records, open conflicts and missing server_seq
 *                         ranges — local and central figures differ until a person decides
 *
 * Every run registers its differences in the discrepancy register (DiscrepancyRegister):
 * open until a person resolves them with a note; never corrected automatically.
 */
final class Reconciler
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly LedgerService $ledger,
        private readonly DiscrepancyRegister $register,
        private readonly BuildSyncStatus $syncStatus,
    ) {}

    public function run(?User $user = null): FinancialReconciliation
    {
        $org = $this->tenant->id();
        $started = now();
        $discrepancies = [];
        $totals = [];
        $add = function (string $check, ?string $reference, int|string|null $expected, int|string|null $actual, ?string $note = null) use (&$discrepancies): void {
            $discrepancies[] = array_filter(compact('check', 'reference', 'expected', 'actual', 'note'), fn ($v) => $v !== null);
        };

        // 1. Balanced entries
        $unbalanced = DB::table('ledger_postings')->where('organization_id', $org)
            ->groupBy('journal_entry_id')
            ->havingRaw("SUM(CASE WHEN direction = 'D' THEN amount ELSE -amount END) <> 0")
            ->pluck('journal_entry_id');
        foreach ($unbalanced as $id) {
            $add('ledger_balanced', (string) DB::table('journal_entries')->where('id', $id)->value('uuid'), 0, null, 'debits ≠ credits');
        }
        $totals['journal_entries'] = DB::table('journal_entries')->where('organization_id', $org)->count();

        // 2. Hash chain
        if (! $this->ledger->verifyChain()) {
            $add('hash_chain', null, 'intact', 'broken');
        }

        // 3. Wallet projections
        $ledgerByAccount = DB::table('ledger_postings')->where('organization_id', $org)
            ->groupBy('ledger_account_id')
            ->selectRaw("ledger_account_id, SUM(CASE WHEN direction = 'C' THEN amount ELSE -amount END) AS balance")
            ->pluck('balance', 'ledger_account_id');
        $subLedger = DB::table('wallet_ledger')->where('organization_id', $org)
            ->groupBy('wallet_account_id')->selectRaw('wallet_account_id, SUM(amount) AS total, MAX(id) AS last_id')->get()->keyBy('wallet_account_id');
        $accounts = DB::table('wallet_accounts as wa')->join('wallets as w', 'w.id', '=', 'wa.wallet_id')
            ->where('wa.organization_id', $org)->select('wa.*', 'w.uuid as wallet_uuid')->get();
        $outstanding = 0;
        foreach ($accounts as $a) {
            $ref = $a->wallet_uuid.':'.$a->type;
            $fromLedger = $a->ledger_account_id !== null ? (int) ($ledgerByAccount[$a->ledger_account_id] ?? 0) : 0;
            $sub = $subLedger->get($a->id);
            $subTotal = (int) ($sub->total ?? 0);
            $lastBalance = $sub !== null ? (int) DB::table('wallet_ledger')->where('id', $sub->last_id)->value('balance_after') : 0;
            $outstanding += (int) $a->balance;

            if ((int) $a->balance !== $fromLedger) {
                $add('wallet_projection', $ref, $fromLedger, (int) $a->balance, 'wallet_accounts vs ledger');
            }
            if ($subTotal !== $fromLedger || $lastBalance !== $fromLedger) {
                $add('wallet_projection', $ref, $fromLedger, $subTotal, 'wallet_ledger vs ledger');
            }
            if ((int) $a->balance < 0) {
                $add('wallet_projection', $ref, '>= 0', (int) $a->balance, 'negative balance');
            }
        }
        $totals['wallet_accounts'] = $accounts->count();
        $totals['outstanding_wallet_credit'] = $outstanding;

        // 4. + 5. Payment intents vs bookings
        $bookings = DB::table('journal_entries as e')
            ->join('ledger_postings as p', 'p.journal_entry_id', '=', 'e.id')
            ->join('ledger_accounts as a', 'a.id', '=', 'p.ledger_account_id')
            ->where('e.organization_id', $org)->where('e.source_type', 'payment_intent')
            ->where('a.code', AccountCode::PspClearing->value)->where('p.direction', 'D')
            ->groupBy('e.source_uuid')->selectRaw('e.source_uuid, COUNT(*) AS n, SUM(p.amount) AS amount')
            ->get()->keyBy('source_uuid');
        $intents = DB::table('payment_intents')->where('organization_id', $org)->get(['uuid', 'status', 'amount', 'requires_review']);
        $succeededTotal = 0;
        foreach ($intents as $intent) {
            $booked = $bookings->get($intent->uuid);
            if ($intent->status === PaymentIntentStatus::Succeeded->value) {
                $succeededTotal += (int) $intent->amount;
                if ($booked === null || (int) $booked->n !== 1 || (int) $booked->amount !== (int) $intent->amount) {
                    $add('payment_bookings', $intent->uuid, (int) $intent->amount, $booked !== null ? (int) $booked->amount : 0, 'succeeded payment not booked exactly once');
                }
            } elseif ($booked !== null) {
                $add('payment_bookings', $intent->uuid, 0, (int) $booked->amount, "booked while {$intent->status}");
            }
            if ((bool) $intent->requires_review) {
                $add('payments_review', $intent->uuid, null, $intent->status, 'provider report could not be applied automatically');
            }
        }
        $totals['payment_intents'] = $intents->count();
        $totals['succeeded_online_payments'] = $succeededTotal;

        // 6. Refunds payable
        $balances = $this->balancesByCode($org);
        $pendingRefunds = (int) DB::table('refunds')->where('organization_id', $org)->where('type', 'payout')->where('status', 'pending')->sum('amount');
        $totals['refunds_payable'] = $balances[AccountCode::RefundsPayable->value] ?? 0;
        if (($balances[AccountCode::RefundsPayable->value] ?? 0) !== $pendingRefunds) {
            $add('refunds_payable', AccountCode::RefundsPayable->value, $pendingRefunds, $balances[AccountCode::RefundsPayable->value] ?? 0);
        }

        // 7. PSP clearing
        $paidOut = (int) DB::table('refunds')->where('organization_id', $org)->where('type', 'payout')->where('status', 'succeeded')->sum('amount');
        $expectedClearing = $succeededTotal - $paidOut;
        $totals['psp_clearing'] = $balances[AccountCode::PspClearing->value] ?? 0;
        if (($balances[AccountCode::PspClearing->value] ?? 0) !== $expectedClearing) {
            $add('psp_clearing', AccountCode::PspClearing->value, $expectedClearing, $balances[AccountCode::PspClearing->value] ?? 0);
        }

        // 8. Sales
        $booked = DB::table('sales as s')
            ->join('ledger_postings as p', 'p.journal_entry_id', '=', 's.journal_entry_id')
            ->join('ledger_accounts as a', 'a.id', '=', 'p.ledger_account_id')
            ->where('s.organization_id', $org)->whereIn('a.code', [AccountCode::WalletCredit->value, AccountCode::OfflineReserved->value])->where('p.direction', 'D')
            ->groupBy('s.id')
            ->selectRaw('s.id, SUM(p.amount) AS booked')->pluck('booked', 'id');
        $lines = DB::table('sale_items')->where('organization_id', $org)->groupBy('sale_id')->selectRaw('sale_id, SUM(line_total) AS total')->pluck('total', 'sale_id');
        $refunded = DB::table('refunds')->where('organization_id', $org)->where('type', 'sale')->where('status', 'succeeded')
            ->groupBy('sale_id')->selectRaw('sale_id, SUM(amount) AS total')->pluck('total', 'sale_id');
        $sales = DB::table('sales')->where('organization_id', $org)->select('id', 'uuid', 'amount', 'refunded_amount')->orderBy('id')->get();
        foreach ($sales as $sale) {
            $amount = (int) $sale->amount;
            if ((int) ($booked[$sale->id] ?? 0) !== $amount) {
                $add('sales', $sale->uuid, $amount, (int) ($booked[$sale->id] ?? 0));
            } elseif (isset($lines[$sale->id]) && (int) $lines[$sale->id] !== $amount) {
                $add('sales', $sale->uuid.':lines', $amount, (int) $lines[$sale->id]);
            } elseif ((int) ($refunded[$sale->id] ?? 0) !== (int) $sale->refunded_amount || (int) $sale->refunded_amount > $amount) {
                $add('sales', $sale->uuid.':refunds', (int) $sale->refunded_amount, (int) ($refunded[$sale->id] ?? 0));
            }
        }
        $totals['sales'] = $sales->count();

        // 9. Offline allocations (Sprint 6): what a local server consumed is exactly the sum of
        //    the offline payments booked from it, and never more than was allocated.
        $offline = DB::table('offline_transactions')->where('organization_id', $org)->where('status', 'accepted')
            ->whereNotNull('sale_id')->groupBy('wallet_reservation_id')
            ->selectRaw('wallet_reservation_id, COUNT(*) AS n, SUM(amount) AS total')->get()->keyBy('wallet_reservation_id');
        $fromAllocation = DB::table('offline_transactions as t')->join('sales as s', 's.id', '=', 't.sale_id')
            ->join('ledger_postings as p', 'p.journal_entry_id', '=', 's.journal_entry_id')
            ->join('ledger_accounts as a', 'a.id', '=', 'p.ledger_account_id')
            ->where('t.organization_id', $org)->where('a.code', AccountCode::OfflineReserved->value)->where('p.direction', 'D')
            ->groupBy('t.wallet_reservation_id')->selectRaw('t.wallet_reservation_id, COUNT(*) AS n, SUM(p.amount) AS total')->get()->keyBy('wallet_reservation_id');
        $allocations = DB::table('wallet_reservations')->where('organization_id', $org)->whereNotNull('local_server_id')
            ->get(['id', 'uuid', 'amount', 'consumed_amount', 'transaction_count']);
        foreach ($allocations as $allocation) {
            $booked = $fromAllocation->get($allocation->id);
            if ((int) $allocation->consumed_amount !== (int) ($booked->total ?? 0) || (int) $allocation->transaction_count !== (int) ($booked->n ?? 0)) {
                $add('offline_allocations', $allocation->uuid, (int) ($booked->total ?? 0), (int) $allocation->consumed_amount, 'consumed ≠ offline sales booked from the allocation');
            }
            if ((int) $allocation->consumed_amount > (int) $allocation->amount) {
                $add('offline_allocations', $allocation->uuid, '<= '.$allocation->amount, (int) $allocation->consumed_amount, 'allocation overspent');
            }
        }
        $totals['offline_allocations'] = $allocations->count();
        $totals['offline_transactions'] = (int) $offline->sum('n');
        $totals['offline_sales'] = (int) $offline->sum('total');

        // 10. Webhooks
        $failed = DB::table('payment_webhooks')->where('organization_id', $org)->where('status', WebhookStatus::Failed->value)->pluck('uuid');
        foreach ($failed as $uuid) {
            $add('webhooks', $uuid, 'processed', 'failed');
        }

        // 11. Offline sync: authorized at a local server, not (yet) booked centrally.
        $quarantined = DB::table('edge_sync_anomalies')->where('organization_id', $org)->where('kind', 'quarantine')->where('status', 'open')
            ->orderBy('id')->get(['uuid', 'code', 'amount']);
        foreach ($quarantined as $q) {
            $add('offline_sync', 'quarantine:'.$q->uuid, $q->amount !== null ? (int) $q->amount : null, 0, 'quarantined record ('.$q->code.')');
        }
        $conflicts = DB::table('offline_transactions')->where('organization_id', $org)->where('status', 'conflict')->orderBy('id')->get(['uuid', 'amount', 'conflict_code']);
        foreach ($conflicts as $c) {
            $add('offline_sync', 'conflict:'.$c->uuid, (int) $c->amount, 0, 'offline conflict ('.$c->conflict_code.') awaiting a decision');
        }
        $missing = 0;
        foreach (LocalServer::query()->where('last_server_seq', '>', 0)->get() as $server) {
            foreach ($this->syncStatus->gaps($server) as $gap) {
                $missing += $gap['to'] - $gap['from'] + 1;
                $add('offline_sync', $server->uuid.':seq:'.$gap['from'].'-'.$gap['to'], 'received', 'missing', 'server_seq range not received');
            }
        }
        $totals['offline_quarantined'] = $quarantined->count();
        $totals['offline_quarantined_amount'] = (int) $quarantined->sum('amount');
        $totals['offline_conflicts'] = $conflicts->count();
        $totals['offline_conflict_amount'] = (int) $conflicts->sum('amount');
        $totals['offline_missing_records'] = $missing;

        $run = FinancialReconciliation::query()->create([
            'uuid' => (string) Str::uuid7(),
            'status' => $discrepancies === [] ? 'balanced' : 'discrepancies',
            'totals' => $totals,
            'discrepancies' => $discrepancies,
            'discrepancy_count' => count($discrepancies),
            'last_journal_entry_id' => DB::table('journal_entries')->where('organization_id', $org)->max('id'),
            'run_by_user_id' => $user?->id,
            'started_at' => $started,
            'completed_at' => now(),
        ]);
        $this->register->register($run);

        return $run;
    }

    /** @return array<string, int> */
    private function balancesByCode(int $org): array
    {
        $rows = DB::table('ledger_postings as p')->join('ledger_accounts as a', 'a.id', '=', 'p.ledger_account_id')
            ->where('p.organization_id', $org)->groupBy('a.code')
            ->selectRaw("a.code, SUM(CASE WHEN p.direction = 'D' THEN p.amount ELSE -p.amount END) AS debit_balance")->get();

        $out = [];
        foreach ($rows as $row) {
            $code = AccountCode::from((string) $row->code);
            $out[$code->value] = $code->normalSide() === 'D' ? (int) $row->debit_balance : -(int) $row->debit_balance;
        }

        return $out;
    }
}
