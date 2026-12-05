<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers\Admin;

use EventOS\Modules\Billing\Models\InvoiceDraft;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * GET admin/finance – financial totals of the platform. Aggregates only, never individual
 * transactions: recurring revenue, billing preparation per month and processed volume.
 */
final class AdminFinanceController
{
    private const MONTHS = 12;

    public function __invoke(): JsonResponse
    {
        $current = DB::table('subscriptions')
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->join('organizations', 'organizations.id', '=', 'subscriptions.organization_id')
            ->whereNull('subscriptions.ended_at');

        $mrr = (int) (clone $current)->whereIn('subscriptions.status', ['active', 'past_due'])
            ->where('organizations.status', 'active')->sum('plans.price_monthly');
        $atRisk = (int) (clone $current)->where('subscriptions.status', 'past_due')->sum('plans.price_monthly');
        $trialPipeline = (int) (clone $current)->where('subscriptions.status', 'trialing')->sum('plans.price_monthly');

        $from = now('UTC')->startOfMonth()->subMonths(self::MONTHS - 1);
        $usage = DB::table('organization_usage_daily')->where('day', '>=', $from->toDateString())
            ->selectRaw("DATE_FORMAT(day, '%Y-%m') as month, sum(sales_volume) as sales, sum(topup_volume) as topups, sum(sales_count) as sales_count")
            ->groupBy('month')->get()->keyBy('month');
        $billing = DB::table('invoice_drafts')->where('period', '>=', $from->format('Y-m'))->where('status', '<>', InvoiceDraft::VOID)
            ->selectRaw('period, status, sum(total) as total, count(*) as n')->groupBy('period', 'status')->get()->groupBy('period');

        $months = [];
        for ($m = $from->copy(); $m->lte(now('UTC')); $m->addMonth()) {
            $key = $m->format('Y-m');
            $rows = $billing[$key] ?? collect();
            $months[] = [
                'month' => $key,
                'pos_volume' => (int) ($usage[$key]->sales ?? 0),
                'topup_volume' => (int) ($usage[$key]->topups ?? 0),
                'sales_count' => (int) ($usage[$key]->sales_count ?? 0),
                'billing_draft' => (int) $rows->where('status', InvoiceDraft::DRAFT)->sum('total'),
                'billing_approved' => (int) $rows->where('status', InvoiceDraft::APPROVED)->sum('total'),
            ];
        }

        $since = now('UTC')->subDays(30)->toDateString();
        $top = DB::table('organization_usage_daily')
            ->join('organizations', 'organizations.id', '=', 'organization_usage_daily.organization_id')
            ->where('day', '>=', $since)
            ->selectRaw('organizations.uuid, organizations.name, sum(sales_volume) as volume, sum(sales_count) as sales')
            ->groupBy('organizations.uuid', 'organizations.name')
            ->orderByDesc('volume')->limit(10)->get()
            ->map(fn ($r) => ['id' => $r->uuid, 'name' => $r->name, 'pos_volume' => (int) $r->volume, 'sales_count' => (int) $r->sales]);

        return response()->json(['data' => [
            'currency' => 'EUR',
            'recurring' => ['mrr' => $mrr, 'arr' => $mrr * 12, 'past_due_mrr' => $atRisk, 'trial_mrr' => $trialPipeline],
            'months' => $months,
            'top_customers_30d' => $top,
            'billing_open' => [
                'drafts' => DB::table('invoice_drafts')->where('status', InvoiceDraft::DRAFT)->count(),
                'total' => (int) DB::table('invoice_drafts')->where('status', InvoiceDraft::DRAFT)->sum('total'),
            ],
        ]]);
    }
}
