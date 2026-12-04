<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers\Admin;

use EventOS\Modules\Billing\Actions\ChangeSubscription;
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
}
