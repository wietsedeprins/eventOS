<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A POS device bound to one terminal. Its P-256 key signs every payment request; the matching
 * client certificate (site CA) authenticates it to the local server (mTLS).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $terminal_id
 * @property int|null $local_server_id
 * @property string $name
 * @property string $status
 * @property string|null $enrollment_code_hash
 * @property Carbon|null $enrollment_expires_at
 * @property string|null $certificate_pem
 * @property string|null $certificate_fingerprint
 * @property string|null $public_key_pem
 * @property int $last_device_seq
 * @property string|null $last_record_hash
 * @property Carbon|null $enrolled_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 * @property-read Terminal $terminal
 * @property-read LocalServer|null $localServer
 */
class PosDevice extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const REVOKED = 'revoked';

    protected $guarded = ['id', 'organization_id', 'uuid'];

    protected $hidden = ['enrollment_code_hash'];

    protected $attributes = ['status' => self::PENDING, 'last_device_seq' => 0];

    protected function casts(): array
    {
        return [
            'last_device_seq' => 'integer',
            'enrollment_expires_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Terminal, $this> */
    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class);
    }

    /** @return BelongsTo<LocalServer, $this> */
    public function localServer(): BelongsTo
    {
        return $this->belongsTo(LocalServer::class);
    }
}
