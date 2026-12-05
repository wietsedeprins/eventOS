<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * A per-customer exception to a plan limit, set by a Platform Admin. A null value is unlimited.
 *
 * @property int $id
 * @property string $limit_key
 * @property int|null $value
 * @property string|null $reason
 * @property int|null $set_by_user_id
 */
class LimitOverride extends Model
{
    use BelongsToOrganization;

    protected $table = 'organization_limit_overrides';

    protected $fillable = ['limit_key', 'value', 'reason', 'set_by_user_id'];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}
