<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Models;

use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Gives a staff member POS access: to every terminal of a point of sale (terminal_id null)
 * or to one terminal. Revoked assignments are kept (revoked_at) for the audit trail.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $point_of_sale_id
 * @property int|null $terminal_id
 * @property int $user_id
 * @property int|null $assigned_by_user_id
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by_user_id
 * @property Carbon $created_at
 * @property-read User $user
 * @property-read PointOfSale $pointOfSale
 * @property-read Terminal|null $terminal
 */
class TerminalAssignment extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id', 'uuid'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<PointOfSale, $this> */
    public function pointOfSale(): BelongsTo
    {
        return $this->belongsTo(PointOfSale::class);
    }

    /** @return BelongsTo<Terminal, $this> */
    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class);
    }
}
