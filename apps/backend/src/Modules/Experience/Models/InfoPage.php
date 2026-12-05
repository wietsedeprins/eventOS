<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * Practical visitor information (getting there, opening hours, accessibility, …).
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property string $category
 * @property array<string, string> $title
 * @property array<string, string> $body
 * @property int $sort_order
 * @property bool $published
 */
class InfoPage extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'experience_info_pages';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['title' => 'array', 'body' => 'array', 'sort_order' => 'integer', 'published' => 'boolean'];
    }

    public const CATEGORIES = ['getting_there', 'parking', 'opening_hours', 'tickets', 'accessibility', 'facilities', 'food_drinks', 'safety', 'lost_found', 'sustainability', 'house_rules', 'other'];
}
