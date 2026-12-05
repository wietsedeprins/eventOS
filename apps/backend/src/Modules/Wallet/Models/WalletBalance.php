<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Projection of the wallet's ledger accounts (2100 / 2110). Written by LedgerService only.
 *
 * @property int $wallet_id
 * @property int $balance
 * @property int $pending_offline
 * @property int|null $last_journal_entry_id
 * @property int $version
 * @property Carbon|null $updated_at
 */
class WalletBalance extends Model
{
    use BelongsToOrganization;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'wallet_id';

    protected $guarded = [];

    protected $attributes = ['balance' => 0, 'pending_offline' => 0, 'version' => 0];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['balance' => 'integer', 'pending_offline' => 'integer', 'version' => 'integer'];
    }
}
