<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An app installation following an event: which notifications it wants and which performances
 * are its favorites (for program change notifications).
 *
 * @property int $id
 * @property int $event_id
 * @property int $push_device_id
 * @property bool $news
 * @property bool $program_changes
 * @property list<string>|null $favorites
 * @property-read PushDevice $device
 */
class PushSubscription extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['news' => 'boolean', 'program_changes' => 'boolean', 'favorites' => 'array'];
    }

    /** @return BelongsTo<PushDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(PushDevice::class, 'push_device_id');
    }
}
