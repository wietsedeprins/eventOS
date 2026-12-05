<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Append-only (database triggers refuse UPDATE/DELETE). Created by LedgerService only.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int|null $event_id
 * @property string $type
 * @property string|null $description
 * @property string $source_type
 * @property string $source_uuid
 * @property Carbon $occurred_at
 * @property string|null $prev_hash
 * @property string $hash
 */
class JournalEntry extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** Microsecond precision: occurred_at is part of the hash chain. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    /** @return HasMany<LedgerPosting, $this> */
    public function postings(): HasMany
    {
        return $this->hasMany(LedgerPosting::class);
    }
}
