<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * A per-customer exception to the plan's modules, set by a Platform Admin.
 *
 * @property int $id
 * @property string $module
 * @property bool $enabled
 * @property string|null $reason
 * @property int|null $set_by_user_id
 */
class ModuleOverride extends Model
{
    use BelongsToOrganization;

    protected $table = 'organization_module_overrides';

    protected $fillable = ['module', 'enabled', 'reason', 'set_by_user_id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
