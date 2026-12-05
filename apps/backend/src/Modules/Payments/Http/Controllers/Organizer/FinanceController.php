<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Http\Controllers\Organizer;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Payments\Finance\FinanceReport;
use EventOS\Modules\Payments\Finance\Reconciler;
use EventOS\Modules\Payments\Models\FinancialReconciliation;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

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
