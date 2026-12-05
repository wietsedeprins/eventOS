<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Models;

use EventOS\Modules\Payments\Enums\WebhookStatus;
use EventOS\Shared\Models\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Inbox of provider notifications. Not tenant-scoped: a notification arrives before we know
 * which organization it concerns (organization_id is filled in once it is matched).
 *
 * @property int $id
 * @property string $uuid
 * @property string $provider
 * @property string|null $provider_event_id
 * @property string|null $event_type
 * @property int|null $organization_id
 * @property int|null $payment_intent_id
 * @property int|null $refund_id
 * @property bool $signature_valid
 * @property array<string, mixed>|null $payload
 * @property WebhookStatus $status
 * @property string|null $error
 * @property int $deliveries
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 */
class PaymentWebhook extends Model
{
    use HasPublicUuid;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'status' => WebhookStatus::class,
            'signature_valid' => 'boolean',
            'payload' => 'array',
            'deliveries' => 'integer',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
