<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Invoicing;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\InvoiceDraft;
use EventOS\Modules\Billing\Models\InvoiceDraftLine;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Billing\Saas\UsageMeter;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Billing preparation for one month (docs/SAAS.md §5). For every customer with a subscription
 * in that month it computes:
 *  - the plan fee, pro rata per day of each subscription segment (trial days are free; a
 *    cancelled subscription is charged until the cancellation),
 *  - the transaction fee: the plan's basis points on the net POS volume of that segment.
 *
 * Re-running recomputes drafts that are still `draft` (manual adjustment lines are kept);
 * approved drafts are never touched. Nothing is sent: a Platform Admin approves and exports.
 */
final class PrepareInvoiceDrafts
{
    public function __construct(
        private readonly UsageMeter $usage,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array{created: int, updated: int, skipped_approved: int, without_charges: int} */
    public function handle(string $period, ?User $by, ?Organization $only = null): array
    {
        [$start, $end] = self::bounds($period);

        if ($start->isAfter(now())) {
            throw new DomainRuleViolation('period_in_future', 'Deze periode is nog niet begonnen.', 422);
        }

        $result = ['created' => 0, 'updated' => 0, 'skipped_approved' => 0, 'without_charges' => 0];

        $organizationIds = Subscription::acrossTenants()
            ->where('started_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))
            ->when($only !== null, fn ($q) => $q->where('organization_id', $only->id))
            ->distinct()->pluck('organization_id');

        foreach (Organization::query()->whereIn('id', $organizationIds)->orderBy('id')->get() as $organization) {
            $outcome = $this->tenant->runAs($organization, fn () => $this->prepare($organization, $period, $start, $end, $by));
            $result[$outcome]++;
        }

        $this->audit->record('billing.drafts_prepared', null, ['period' => $period] + $result, false, $by);

        return $result;
    }

    /** @return array{0: Carbon, 1: Carbon} [first instant, first instant of the next month), UTC */
    public static function bounds(string $period): array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw new DomainRuleViolation('invalid_period', 'Een periode heeft de vorm JJJJ-MM.', 422);
        }
        $start = Carbon::createFromFormat('Y-m-d H:i:s', "{$period}-01 00:00:00", 'UTC');

        return [$start, $start->copy()->addMonth()];
    }

    private function prepare(Organization $organization, string $period, Carbon $start, Carbon $end, ?User $by): string
    {
        return DB::transaction(function () use ($organization, $period, $start, $end, $by): string {
            $draft = InvoiceDraft::query()->where('period', $period)->where('status', '<>', InvoiceDraft::VOID)->lockForUpdate()->first();

            if ($draft !== null && ! $draft->isEditable()) {
                return 'skipped_approved';
            }

            [$lines, $basis] = $this->compute($organization, $start, $end);
            $adjustments = $draft?->lines()->where('kind', InvoiceDraftLine::ADJUSTMENT)->get() ?? collect();

            if ($draft === null && collect($lines)->every(fn ($l) => $l['amount'] === 0)) {
                return 'without_charges';
            }

            $isNew = $draft === null;
            $draft ??= new InvoiceDraft(['period' => $period, 'status' => InvoiceDraft::DRAFT]);
            $draft->fill([
                'currency' => $organization->default_currency,
                'basis' => $basis,
                'generated_at' => now(),
                'total' => array_sum(array_column($lines, 'amount')) + (int) $adjustments->sum('amount'),
            ])->save();

            $draft->lines()->where('kind', '<>', InvoiceDraftLine::ADJUSTMENT)->delete();
            foreach ($lines as $line) {
                $draft->lines()->create($line);
            }

            $this->audit->record($isNew ? 'billing.draft_created' : 'billing.draft_recomputed', $draft, ['period' => $period, 'total' => $draft->total], $organization, $by);

            return $isNew ? 'created' : 'updated';
        });
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} */
    private function compute(Organization $organization, Carbon $start, Carbon $end): array
    {
        $daysInMonth = $start->daysInMonth;
        $lines = [];
        $segments = [];

        $subscriptions = Subscription::query()->with('plan')
            ->where('started_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))
            ->orderBy('started_at')->get();

        foreach ($subscriptions as $subscription) {
            $plan = $subscription->plan;
            $from = $subscription->started_at->max($start);
            if ($subscription->trial_ends_at !== null) {
                $from = $from->max($subscription->trial_ends_at);
            }
            $until = $end->copy();
            if ($subscription->ended_at !== null) {
                $until = $until->min($subscription->ended_at);
            }
            if ($subscription->status === SubscriptionStatus::Cancelled && $subscription->status_changed_at !== null) {
                $until = $until->min($subscription->status_changed_at);
            }

            // Whole days: a day started on the plan is charged on that plan.
            $chargeableDays = $from->lt($until) ? (int) ceil($from->diffInSeconds($until) / 86400) : 0;
            $chargeableDays = min($chargeableDays, $daysInMonth);
            $label = $from->lt($until)
                ? $from->format('j').'–'.$until->copy()->subSecond()->format('j M Y')
                : null;

            if ($chargeableDays > 0) {
                $amount = (int) round($plan->price_monthly * $chargeableDays / $daysInMonth);
                $lines[] = [
                    'kind' => InvoiceDraftLine::PLAN,
                    'description' => "Pakket {$plan->name} ({$label}, {$chargeableDays}/{$daysInMonth} dagen)",
                    'quantity' => number_format($chargeableDays / $daysInMonth, 4, '.', ''),
                    'unit_amount' => $plan->price_monthly,
                    'amount' => $amount,
                ];
            }

            $volume = 0;
            $segmentFrom = $subscription->started_at->max($start);
            if ($plan->transaction_fee_bps > 0 && $segmentFrom->lt($until)) {
                $volume = $this->usage->activity($organization->id, $segmentFrom, $until)['sales_volume'];
                $fee = intdiv($volume * $plan->transaction_fee_bps + 5000, 10000);
                if ($fee > 0) {
                    $lines[] = [
                        'kind' => InvoiceDraftLine::TRANSACTION_FEE,
                        'description' => 'Transactiekost '.number_format($plan->transaction_fee_bps / 100, 2, ',', '').' % op '.number_format($volume / 100, 2, ',', '.').' '.$organization->default_currency.' kassavolume',
                        'quantity' => number_format($plan->transaction_fee_bps / 10000, 4, '.', ''),
                        'unit_amount' => $volume,
                        'amount' => $fee,
                    ];
                }
            }

            $segments[] = [
                'subscription' => $subscription->uuid,
                'plan' => $plan->key,
                'price_monthly' => $plan->price_monthly,
                'transaction_fee_bps' => $plan->transaction_fee_bps,
                'status' => $subscription->status->value,
                'charged_from' => $from->lt($until) ? $from->toIso8601ZuluString() : null,
                'charged_until' => $from->lt($until) ? $until->toIso8601ZuluString() : null,
                'chargeable_days' => $chargeableDays,
                'pos_volume' => $volume,
            ];
        }

        return [$lines, [
            'period_start' => $start->toIso8601ZuluString(),
            'period_end' => $end->toIso8601ZuluString(),
            'days_in_month' => $daysInMonth,
            'segments' => $segments,
            'method' => 'v1: plan pro rata per dag, transactiekost op netto kassavolume',
        ]];
    }
}
