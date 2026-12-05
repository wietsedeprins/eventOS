<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers;

use EventOS\Modules\Billing\Http\Resources\PlanResource;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Billing\Saas\EntitlementService;
use EventOS\Modules\Billing\Saas\ModuleCatalog;
use EventOS\Modules\Billing\Saas\UsageReport;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** What the current customer's plan includes, and how much of it is used. */
final class EntitlementController
{
    /** Every member may see which modules are on: the portal shows or hides its screens with it. */
    public function show(Organization $organization, EntitlementService $entitlements): JsonResponse
    {
        Gate::authorize('view', $organization);
        $snapshot = $entitlements->snapshot($organization->id);
        $catalog = ModuleCatalog::all();
        $limitCatalog = ModuleCatalog::limits();

        return response()->json(['data' => [
            'plan' => $snapshot['plan'],
            'subscription_status' => $snapshot['subscription_status'],
            'modules' => collect($snapshot['modules'])->map(fn ($m, $key) => ['key' => $key] + $catalog[$key] + $m)->values(),
            'limits' => collect($snapshot['limits'])->map(fn ($l, $key) => ['key' => $key, 'name' => $limitCatalog[$key]['name'], 'limit' => $l['limit'], 'used' => $l['used']])->values(),
        ]]);
    }

    public function usage(Request $request, Organization $organization, UsageReport $report): JsonResponse
    {
        Gate::authorize('viewSubscription', $organization);
        $days = (int) ($request->validate(['days' => ['sometimes', 'integer', 'min:7', 'max:366']])['days'] ?? 30);

        return response()->json(['data' => $report->build($organization->id, $days)]);
    }

    /** The plans on offer, to compare with the current one. Changing plan goes through EventOS. */
    public function plans(Organization $organization): JsonResponse
    {
        Gate::authorize('viewSubscription', $organization);

        return response()->json([
            'data' => PlanResource::collection(Plan::query()->where('is_active', true)->orderBy('sort_order')->orderBy('price_monthly')->get())->resolve(),
            'meta' => ['modules' => ModuleCatalog::all(), 'limits' => ModuleCatalog::limits()],
        ]);
    }
}
