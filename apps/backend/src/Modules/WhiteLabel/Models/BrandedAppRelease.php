<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * One store build of a branded app (release register, docs/BRANDED-APPS.md §5).
 *
 * @property int $id
 * @property string $uuid
 * @property int $branded_app_id
 * @property string $platform
 * @property string $version
 * @property int $build_number
 * @property string $track
 * @property string $status
 * @property string|null $source_commit
 * @property string|null $notes
 * @property string|null $ci_run_url
 */
class BrandedAppRelease extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const PLATFORMS = ['ios', 'android'];

    public const TRACKS = ['internal', 'beta', 'production'];

    public const STATUSES = ['queued', 'building', 'submitted', 'released', 'failed', 'rejected'];

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['build_number' => 'integer'];
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->uuid,
            'platform' => $this->platform,
            'version' => $this->version,
            'build_number' => $this->build_number,
            'track' => $this->track,
            'status' => $this->status,
            'source_commit' => $this->source_commit,
            'notes' => $this->notes,
            'ci_run_url' => $this->ci_run_url,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
