<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Http\Controllers\Organizer;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Payments\Finance\DiscrepancyRegister;
use EventOS\Modules\Payments\Finance\FinanceReport;
use EventOS\Modules\Payments\Finance\Reconciler;
use EventOS\Modules\Payments\Finance\RevenueReport;
use EventOS\Modules\Payments\Models\FinancialDiscrepancy;
use EventOS\Modules\Payments\Models\FinancialReconciliation;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class FinanceController
{
    public function report(Organization $organization, Event $event, FinanceReport $report): JsonResponse
    {
        Gate::authorize('viewFinance', $event);

        return response()->json(['data' => $report->for($event)]);
    }

    public function reconciliations(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewFinance', $organization);

        $runs = FinancialReconciliation::query()->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => $runs->map(fn (FinancialReconciliation $r) => self::present($r, false))->values()]);
    }

    public function reconcile(Request $request, Organization $organization, Reconciler $reconciler): JsonResponse
    {
        Gate::authorize('viewFinance', $organization);
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => self::present($reconciler->run($user), true)], 201);
    }

    public function reconciliation(Organization $organization, string $reconciliation): JsonResponse
    {
        Gate::authorize('viewFinance', $organization);

        return response()->json(['data' => self::present(FinancialReconciliation::query()->where('uuid', $reconciliation)->firstOrFail(), true)]);
    }

    /** Revenue per point of sale, terminal and channel, top-ups, refunds, open allocations, differences (Sprint 8). */
    public function revenue(Organization $organization, Event $event, RevenueReport $report): JsonResponse
    {
        Gate::authorize('viewFinance', $event);

        return response()->json(['data' => $report->forEvent($event)]);
    }

    /** Revenue per event of the organization (Sprint 8). */
    public function organizationRevenue(Organization $organization, RevenueReport $report): JsonResponse
    {
        Gate::authorize('viewFinance', $organization);

        return response()->json(['data' => $report->forOrganization($organization)]);
    }

    /** The register of reconciliation differences (Sprint 8). */
    public function discrepancies(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewFinance', $organization);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([FinancialDiscrepancy::OPEN, FinancialDiscrepancy::RESOLVED])],
            'check' => ['nullable', 'string', 'max:40'],
        ]);
        $rows = FinancialDiscrepancy::query()
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['check'] ?? null, fn ($q, $v) => $q->where('check_code', $v))
            ->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($rows->items())->map(fn (FinancialDiscrepancy $d) => RevenueReport::discrepancy($d))->all(),
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()],
        ]);
    }

    /**
     * Closes a difference: a person, a note, an audit entry. No booking is made here — a
     * correction happens through its own auditable flow and is referenced.
     */
    public function resolveDiscrepancy(Request $request, Organization $organization, string $discrepancy, DiscrepancyRegister $register): JsonResponse
    {
        Gate::authorize('viewFinance', $organization);
        $data = $request->validate([
            'resolution' => ['required', Rule::in(['explained', 'corrected'])],
            'note' => ['required', 'string', 'min:10', 'max:1000'],
            'correction_reference' => ['nullable', 'required_if:resolution,corrected', 'string', 'max:120'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $model = FinancialDiscrepancy::query()->where('uuid', $discrepancy)->firstOrFail();

        return response()->json(['data' => RevenueReport::discrepancy($register->resolve($model, $data['resolution'], $data['note'], $data['correction_reference'] ?? null, $user))]);
    }

    /** @return array<string, mixed> */
    private static function present(FinancialReconciliation $run, bool $details): array
    {
        return [
            'id' => $run->uuid,
            'status' => $run->status,
            'discrepancy_count' => $run->discrepancy_count,
            'totals' => $run->totals,
            'discrepancies' => $details ? $run->discrepancies : null,
            'started_at' => $run->started_at->toIso8601ZuluString(),
            'completed_at' => $run->completed_at?->toIso8601ZuluString(),
        ];
    }
}
