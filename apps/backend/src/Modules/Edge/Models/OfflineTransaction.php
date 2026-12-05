<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A payment authorized by a local server and received by the cloud (sync). The two signed
 * payloads are stored verbatim: they are the evidence for the booking.
 *
 *  accepted    → booked as a sale from the allocation (D 2110.W);
 *  conflict    → not booked, waits for an organizer (accept or write off);
 *  written_off → organizer decided not to charge the wallet (the loss is the organizer's).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $local_server_id
 * @property int $pos_device_id
 * @property int $terminal_id
 * @property int $wallet_id
 * @property int $wallet_reservation_id
 * @property int|null $sale_id
 * @property string $batch_uuid
 * @property int $device_seq
 * @property int $server_seq
 * @property int $amount
 * @property string $status
 * @property string|null $conflict_code
 * @property list<string>|null $flags
 * @property string $record_hash
 * @property string $device_payload
 * @property string $device_signature
 * @property string $server_payload
 * @property string $server_signature
 * @property Carbon $authorized_at
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by_user_id
 * @property string|null $resolution_note
 * @property-read Wallet $wallet
 * @property-read WalletReservation $reservation
 * @property-read Sale|null $sale
 * @property-read PosDevice $device
 * @property-read LocalServer $localServer
 */
class OfflineTransaction extends Model
{
    use BelongsToOrganization;

    public const ACCEPTED = 'accepted';

    public const CONFLICT = 'conflict';

    public const WRITTEN_OFF = 'written_off';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'flags' => 'array',
            'amount' => 'integer',
            'device_seq' => 'integer',
            'server_seq' => 'integer',
            'authorized_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    /** @return BelongsTo<WalletReservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(WalletReservation::class, 'wallet_reservation_id');
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<PosDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'pos_device_id');
    }

    /** @return BelongsTo<LocalServer, $this> */
    public function localServer(): BelongsTo
    {
        return $this->belongsTo(LocalServer::class);
    }
}
