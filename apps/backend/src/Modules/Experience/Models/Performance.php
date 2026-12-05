<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A performance: an artist on a stage at a time. Times are stored in UTC.
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property int $artist_id
 * @property int $stage_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property array<string, string>|null $title
 * @property array<string, string>|null $description
 * @property string $status
 * @property Carbon|null $changed_at
 * @property-read Artist $artist
 * @property-read Stage $stage
 */
class Performance extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'experience_performances';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'title' => 'array', 'description' => 'array', 'changed_at' => 'datetime'];
    }

    public const SCHEDULED = 'scheduled';

    public const CANCELLED = 'cancelled';

    /** @return BelongsTo<Artist, $this> */
    public function artist(): BelongsTo
    {
        return $this->belongsTo(Artist::class);
    }

    /** @return BelongsTo<Stage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }
}
