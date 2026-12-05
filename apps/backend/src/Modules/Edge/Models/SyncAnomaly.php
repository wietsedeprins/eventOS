<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An entry in the sync anomaly register (Sprint 8).
 *
 *  quarantine → a record that could not be accepted; kept verbatim, never booked;
 *  review     → a stored offline transaction with review flags.
 *
 * Only a person closes an anomaly, always with a note (audited).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $local_server_id
 * @property string $kind
 * @property string $code
 * @property string $fingerprint
 * @property string|null $tx
 * @property int|null $offline_transaction_id
 * @property string|null $batch_uuid
 * @property int|null $server_seq
 * @property int|null $device_seq
 * @property int|null $amount
 * @property string|null $allocation_uuid
 * @property string|null $wallet_uuid
 * @property string|null $device_uuid
 * @property string|null $record
 * @property list<string>|null $flags
 * @property int $occurrences
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property string $status
 * @property string|null $resolution
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by_user_id
 * @property string|null $resolution_note
 * @property-read LocalServer $localServer
 * @property-read OfflineTransaction|null $transaction
 */
class SyncAnomaly extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const QUARANTINE = 'quarantine';

    public const REVIEW = 'review';

    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $table = 'edge_sync_anomalies';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'flags' => 'array',
            'amount' => 'integer',
            'server_seq' => 'integer',
            'device_seq' => 'integer',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LocalServer, $this> */
    public function localServer(): BelongsTo
    {
        return $this->belongsTo(LocalServer::class);
    }

    /** @return BelongsTo<OfflineTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(OfflineTransaction::class, 'offline_transaction_id');
    }
}
