<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Models;

use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $plan_id
 * @property SubscriptionStatus $status
 * @property string|null $status_reason
 * @property Carbon|null $status_changed_at
 * @property Carbon|null $trial_ends_at
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 * @property-read Plan $plan
 */
class Subscription extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'uuid', 'organization_id', 'is_current'];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'trial_ends_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
