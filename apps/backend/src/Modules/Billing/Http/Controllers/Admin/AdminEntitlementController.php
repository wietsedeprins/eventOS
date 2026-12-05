<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers\Admin;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Billing\Models\LimitOverride;
use EventOS\Modules\Billing\Models\ModuleOverride;
use EventOS\Modules\Billing\Saas\EntitlementService;
use EventOS\Modules\Billing\Saas\ModuleCatalog;
use EventOS\Modules\Billing\Saas\UsageReport;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Module management per customer: exceptions to the plan, always with a reason, audited. */
final class AdminEntitlementController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
        private readonly EntitlementService $entitlements,
    ) {}

    /** PUT admin/organizations/{organization}/modules/{module} {mode: plan|on|off, reason} */
    public function module(Request $request, Organization $organization, string $module): JsonResponse
    {
        if (! in_array($module, ModuleCatalog::keys(), true)) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate([
            'mode' => ['required', Rule::in(['plan', 'on', 'off'])],
            'reason' => ['required_unless:mode,plan', 'nullable', 'string', 'max:255'],
        ]);

        $this->tenant->runAs($organization, fn () => DB::transaction(function () use ($organization, $module, $data, $request): void {
            $existing = ModuleOverride::query()->where('module', $module)->lockForUpdate()->first();
            $before = $existing === null ? 'plan' : ($existing->enabled ? 'on' : 'off');

            if ($data['mode'] === 'plan') {
                $existing?->delete();
            } else {
                ModuleOverride::query()->updateOrCreate(['module' => $module], [
                    'enabled' => $data['mode'] === 'on', 'reason' => $data['reason'], 'set_by_user_id' => $request->user()->id,
                ]);
            }

            if ($before !== $data['mode']) {
                $this->audit->record('customer.module_override', $organization, ['module' => $module, 'from' => $before, 'to' => $data['mode'], 'reason' => $data['reason'] ?? null], $organization);
            }
        }));

        return $this->respond($organization);
    }

    /** PUT admin/organizations/{organization}/limits/{limit} {mode: plan|custom|unlimited, value, reason} */
    public function limit(Request $request, Organization $organization, string $limit): JsonResponse
    {
        if (! in_array($limit, ModuleCatalog::limitKeys(), true)) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate([
            'mode' => ['required', Rule::in(['plan', 'custom', 'unlimited'])],
            'value' => ['required_if:mode,custom', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'reason' => ['required_unless:mode,plan', 'nullable', 'string', 'max:255'],
        ]);

        $this->tenant->runAs($organization, fn () => DB::transaction(function () use ($organization, $limit, $data, $request): void {
            $existing = LimitOverride::query()->where('limit_key', $limit)->lockForUpdate()->first();
            $before = $existing === null ? 'plan' : ($existing->value === null ? 'unlimited' : (string) $existing->value);

            if ($data['mode'] === 'plan') {
                $existing?->delete();
                $after = 'plan';
            } else {
                $value = $data['mode'] === 'unlimited' ? null : (int) $data['value'];
                LimitOverride::query()->updateOrCreate(['limit_key' => $limit], [
                    'value' => $value, 'reason' => $data['reason'], 'set_by_user_id' => $request->user()->id,
                ]);
                $after = $value === null ? 'unlimited' : (string) $value;
            }

            if ($before !== $after) {
                $this->audit->record('customer.limit_override', $organization, ['limit' => $limit, 'from' => $before, 'to' => $after, 'reason' => $data['reason'] ?? null], $organization);
            }
        }));

        return $this->respond($organization);
    }

    public function usage(Request $request, Organization $organization, UsageReport $report): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['sometimes', 'integer', 'min:7', 'max:366']])['days'] ?? 90);

        return response()->json(['data' => $report->build($organization->id, $days)]);
    }

    private function respond(Organization $organization): JsonResponse
    {
        $snapshot = $this->entitlements->snapshot($organization->id);
        $catalog = ModuleCatalog::all();
        $limits = ModuleCatalog::limits();

        return response()->json(['data' => [
            'modules' => collect($snapshot['modules'])->map(fn ($m, $key) => ['key' => $key] + $catalog[$key] + $m)->values(),
            'limits' => collect($snapshot['limits'])->map(fn ($l, $key) => ['key' => $key, 'name' => $limits[$key]['name']] + $l)->values(),
        ]]);
    }
}
