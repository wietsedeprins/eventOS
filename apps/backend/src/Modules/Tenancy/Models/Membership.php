<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Models;

use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A user's membership of an organization (table organization_user).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $user_id
 * @property int $role_id
 * @property MembershipStatus $status
 * @property int|null $invited_by_user_id
 * @property Carbon|null $joined_at
 * @property-read User $user
 * @property-read Role $role
 */
class Membership extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'organization_user';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['status' => MembershipStatus::class, 'joined_at' => 'datetime'];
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

    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active;
    }

    public function isAdmin(): bool
    {
        return $this->role->key === SystemRoles::ORGANIZATION_ADMIN;
    }

    public function hasPermission(string $permission): bool
    {
        return $this->isActive() && $this->role->grants($permission);
    }
}
