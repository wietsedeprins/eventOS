<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers\Admin;

use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Actions\ChangeSubscriptionStatus;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Http\Resources\SubscriptionResource;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class AdminSubscriptionController
{
    /** Current subscriptions of all organizations. */
    public function all(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'plan' => ['sometimes', 'string', 'max:64'],
            'status' => ['sometimes', Rule::enum(SubscriptionStatus::class)],
        ]);

        $subscriptions = Subscription::acrossTenants()
            ->with(['plan', 'organization'])
            ->whereNull('ended_at')
            ->when($request->filled('plan'), fn ($q) => $q->whereIn('plan_id', Plan::query()->select('id')->where('key', $request->string('plan')->value())))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return SubscriptionResource::collection($subscriptions);
    }

    /** Subscription history of one organization. */
    public function index(Organization $organization, TenantContext $tenant): AnonymousResourceCollection
    {
        return $tenant->runAs($organization, fn () => SubscriptionResource::collection(
            Subscription::query()->with('plan')->orderByDesc('id')->get(),
        ));
    }

    public function store(Request $request, Organization $organization, ChangeSubscription $change): JsonResponse
    {
        $data = $request->validate([
            'plan' => ['required', 'string', Rule::exists('plans', 'key')->where('is_active', true)],
            'status' => ['sometimes', Rule::enum(SubscriptionStatus::class)],
        ]);

        $subscription = $change->handle(
            $organization,
            Plan::query()->where('key', $data['plan'])->firstOrFail(),
            isset($data['status']) ? SubscriptionStatus::from($data['status']) : null,
        );

        return SubscriptionResource::make($subscription->load('plan'))->response()->setStatusCode(201);
    }

    /** POST admin/organizations/{organization}/subscription/status {status, reason} */
    public function changeStatus(Request $request, Organization $organization, ChangeSubscriptionStatus $change): SubscriptionResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(SubscriptionStatus::class)->except([SubscriptionStatus::Trialing])],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        return SubscriptionResource::make($change->handle($organization, SubscriptionStatus::from($data['status']), $data['reason'], $request->user())->load('plan'));
    }
}
