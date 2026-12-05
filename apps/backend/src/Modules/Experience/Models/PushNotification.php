<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A push notification sent to the app installations subscribed to an event.
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property string $kind
 * @property array<string, string> $title
 * @property array<string, string> $body
 * @property array<string, string>|null $data
 * @property string $audience
 * @property string|null $performance_uuid
 * @property string $status
 * @property int $recipients
 * @property int $delivered
 * @property int $failed
 * @property int|null $created_by_user_id
 * @property Carbon|null $sent_at
 */
class PushNotification extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'push_notifications';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['title' => 'array', 'body' => 'array', 'data' => 'array', 'recipients' => 'integer', 'delivered' => 'integer', 'failed' => 'integer', 'sent_at' => 'datetime'];
    }
}
