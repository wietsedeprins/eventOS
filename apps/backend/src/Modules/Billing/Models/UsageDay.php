<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Daily usage facts of one customer (eventos:usage:snapshot).
 *
 * @property int $id
 * @property Carbon $day
 * @property int $members
 * @property int $events
 * @property int $events_live
 * @property int $terminals
 * @property int $sales_count
 * @property int $sales_volume
 * @property int $topup_volume
 * @property int $wallets_created
 * @property string $currency
 */
class UsageDay extends Model
{
    use BelongsToOrganization;

    protected $table = 'organization_usage_daily';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'members' => 'integer', 'events' => 'integer', 'events_live' => 'integer', 'terminals' => 'integer',
            'sales_count' => 'integer', 'sales_volume' => 'integer', 'topup_volume' => 'integer', 'wallets_created' => 'integer',
        ];
    }
}
