<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Models;

use EventOS\Modules\Identity\Enums\RoleScope;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $key
 * @property RoleScope $scope
 * @property string|null $description
 */
class Permission extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['scope' => RoleScope::class];
    }
}
