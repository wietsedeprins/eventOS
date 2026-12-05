<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Offline budget: credit moved from available (2100.W) to offline_reserved (2110.W) so a
 * device can spend it without a connection. Settlement of offline spending is a later sprint;
 * an unused reservation is released (manually or on expiry) back to available.
 *
 * @property int $id
 * @property string $uuid
 * @property int $wallet_id
 * @property string $purpose
 * @property int $amount
 * @property int $consumed_amount
 * @property string $status
 * @property int|null $visitor_device_id
 * @property string $idempotency_key
 * @property Carbon $expires_at
 * @property int $journal_entry_id
 * @property int|null $release_journal_entry_id
 * @property Carbon|null $released_at
 * @property Carbon $created_at
 */
class WalletReservation extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const ACTIVE = 'active';

    public const RELEASED = 'released';

    public const EXPIRED = 'expired';

    /** Released after the local server reported every offline payment (Sprint 6). */
    public const SETTLED = 'settled';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['consumed_amount' => 0, 'status' => self::ACTIVE, 'purpose' => 'offline_budget'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'consumed_amount' => 'integer',
            'expires_at' => 'datetime',
            'released_at' => 'datetime',
            'recall_requested_at' => 'datetime',
            'transaction_count' => 'integer',
        ];
    }

    public function remaining(): int
    {
        return $this->amount - $this->consumed_amount;
    }
}
