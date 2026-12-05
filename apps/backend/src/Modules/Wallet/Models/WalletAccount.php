<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A sub-account of a wallet with its balance projection (ledger accounts 2100.W / 2110.W).
 * Written by LedgerService only, inside the transaction that books the journal entry, under
 * a row lock. The database refuses a negative balance (CHECK balance >= 0).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $wallet_id
 * @property string $type
 * @property int|null $ledger_account_id
 * @property int $balance
 * @property int $version
 * @property int|null $last_journal_entry_id
 * @property Carbon|null $updated_at
 */
class WalletAccount extends Model
{
    use BelongsToOrganization;

    public const AVAILABLE = 'available';

    public const OFFLINE_RESERVED = 'offline_reserved';

    public const CREATED_AT = null;

    protected $guarded = ['id'];

    protected $attributes = ['balance' => 0, 'version' => 0];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['balance' => 'integer', 'version' => 'integer'];
    }
}
