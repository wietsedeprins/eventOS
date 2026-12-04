<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers;

use EventOS\Modules\Billing\Http\Resources\SubscriptionResource;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class SubscriptionController
{
    public function show(Organization $organization): JsonResponse|SubscriptionResource
    {
        Gate::authorize('viewSubscription', $organization);

        $subscription = Subscription::query()->with('plan')->whereNull('ended_at')->first();

        return $subscription === null
            ? response()->json(['data' => null])
            : SubscriptionResource::make($subscription);
    }
}
