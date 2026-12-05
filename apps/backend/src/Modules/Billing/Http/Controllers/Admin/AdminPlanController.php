<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers\Admin;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Billing\Http\Resources\PlanResource;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Billing\Saas\ModuleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AdminPlanController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): AnonymousResourceCollection
    {
        return PlanResource::collection(Plan::query()->orderBy('sort_order')->orderBy('price_monthly')->get())
            ->additional(['meta' => ['modules' => ModuleCatalog::all(), 'limits' => ModuleCatalog::limits()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->normalize($request->validate($this->rules(null)));

        $plan = DB::transaction(function () use ($data): Plan {
            $plan = Plan::query()->create($data);
            $this->ensureSingleDefault($plan);
            $this->audit->record('plan.created', $plan, ['key' => $plan->key], false);

            return $plan;
        });

        return PlanResource::make($plan->refresh())->response()->setStatusCode(201);
    }

    public function update(Request $request, Plan $plan): PlanResource
    {
        $data = $this->normalize($request->validate($this->rules($plan)));

        DB::transaction(function () use ($plan, $data): void {
            $original = $plan->getOriginal();
            $plan->fill($data)->save();
            $this->ensureSingleDefault($plan);

            if ($plan->wasChanged()) {
                $this->audit->record('plan.updated', $plan, AuditLogger::diff($original, $plan), false);
            }
        });

        return PlanResource::make($plan);
    }

    /** @return array<string, mixed> */
    private function rules(?Plan $plan): array
    {
        $required = $plan === null ? 'required' : 'sometimes';

        return [
            'key' => [$required, 'string', 'max:64', 'regex:/^[a-z0-9_]+$/', Rule::unique('plans', 'key')->ignore($plan?->id)],
            'name' => [$required, 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'price_monthly' => [$required, 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            // Only known limit keys; a missing key means unlimited.
            'limits' => ['sometimes', 'nullable', 'array:'.implode(',', ModuleCatalog::limitKeys())],
            'limits.*' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'modules' => ['sometimes', 'array'],
            'modules.*' => ['string', 'distinct', Rule::in(ModuleCatalog::keys())],
            'transaction_fee_bps' => ['sometimes', 'integer', 'min:0', 'max:2000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        if (array_key_exists('limits', $data)) {
            $data['limits'] = array_filter($data['limits'] ?? [], fn ($v) => $v !== null);
        }
        if (array_key_exists('modules', $data)) {
            $data['modules'] = array_values(array_intersect(ModuleCatalog::keys(), $data['modules']));
        }

        return $data;
    }

    private function ensureSingleDefault(Plan $plan): void
    {
        if ($plan->is_default) {
            Plan::query()->whereKeyNot($plan->id)->where('is_default', true)->update(['is_default' => false]);
        }
    }
}
