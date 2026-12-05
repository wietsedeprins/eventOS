<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * A stage (podium) of an event.
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property array<string, string> $name
 * @property array<string, string>|null $description
 * @property string|null $color
 * @property int $sort_order
 */
class Stage extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'experience_stages';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['name' => 'array', 'description' => 'array', 'sort_order' => 'integer'];
    }
}
