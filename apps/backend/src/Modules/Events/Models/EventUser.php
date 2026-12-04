<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Models;

use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $user_id
 * @property int $role_id
 * @property int|null $assigned_by_user_id
 * @property Carbon $created_at
 * @property-read User $user
 * @property-read Role $role
 * @property-read Event $event
 */
class EventUser extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'event_users';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
