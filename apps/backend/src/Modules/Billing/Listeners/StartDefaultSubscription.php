<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Listeners;

use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Tenancy\Events\OrganizationCreated;

/** Every new organization starts on the default plan (if one is configured). */
final class StartDefaultSubscription
{
    public function __construct(private readonly ChangeSubscription $change) {}

    public function handle(OrganizationCreated $event): void
    {
        $plan = Plan::query()->where('is_default', true)->where('is_active', true)->first();

        if ($plan !== null) {
            $this->change->handle($event->organization, $plan);
        }
    }
}
