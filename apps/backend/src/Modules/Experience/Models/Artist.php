<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * An artist (or act) appearing at an event.
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property string $name
 * @property array<string, string>|null $bio
 * @property string|null $genre
 * @property string|null $country
 * @property string|null $image_path
 * @property array<string, string>|null $links
 * @property bool $published
 */
class Artist extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'experience_artists';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['bio' => 'array', 'links' => 'array', 'published' => 'boolean'];
    }

    public function imageUrl(): ?string
    {
        return $this->image_path !== null ? Storage::disk('public')->url($this->image_path) : null;
    }
}
