<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A news item. published_at null = draft, in the future = scheduled.
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property array<string, string> $title
 * @property array<string, string> $body
 * @property bool $pinned
 * @property Carbon|null $published_at
 * @property int|null $push_notification_id
 * @property int|null $created_by_user_id
 */
class NewsPost extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'experience_news_posts';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['title' => 'array', 'body' => 'array', 'pinned' => 'boolean', 'published_at' => 'datetime'];
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null && $this->published_at->lessThanOrEqualTo(now());
    }
}
