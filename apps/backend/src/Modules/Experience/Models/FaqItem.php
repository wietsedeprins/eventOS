<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * A frequently asked question.
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property array<string, string>|null $category
 * @property array<string, string> $question
 * @property array<string, string> $answer
 * @property int $sort_order
 * @property bool $published
 */
class FaqItem extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'experience_faq_items';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['category' => 'array', 'question' => 'array', 'answer' => 'array', 'sort_order' => 'integer', 'published' => 'boolean'];
    }
}
