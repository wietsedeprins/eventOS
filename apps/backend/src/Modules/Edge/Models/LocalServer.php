<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Modules\Events\Models\Event;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * EventOS Local Server: the on-site authority for offline wallet payments of one event.
 *
 * Registered by an organizer (one-time enrollment code, 15 minutes), then enrolled by the
 * server itself: it sends a CSR, receives a TLS certificate from the event's site CA and an
 * API token (stored here only as a SHA-256 hash).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property string $name
 * @property string $status
 * @property string|null $enrollment_code_hash
 * @property Carbon|null $enrollment_expires_at
 * @property string|null $token_hash
 * @property string|null $certificate_pem
 * @property string|null $certificate_fingerprint
 * @property string|null $public_key_pem
 * @property list<string>|null $hostnames
 * @property string|null $software_version
 * @property int $last_server_seq
 * @property string|null $last_record_hash
 * @property array<string, mixed>|null $last_status
 * @property Carbon|null $enrolled_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $last_sync_at
 * @property Carbon|null $revoked_at
 * @property-read Event $event
 */
class LocalServer extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const REVOKED = 'revoked';

    protected $guarded = ['id', 'organization_id', 'uuid'];

    protected $hidden = ['enrollment_code_hash', 'token_hash'];

    protected $attributes = ['status' => self::PENDING, 'last_server_seq' => 0];

    protected function casts(): array
    {
        return [
            'hostnames' => 'array',
            'last_status' => 'array',
            'last_server_seq' => 'integer',
            'enrollment_expires_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
