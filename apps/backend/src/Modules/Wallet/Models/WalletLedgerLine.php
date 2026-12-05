<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only wallet sub-ledger (table wallet_ledger): one line per posting on a wallet
 * account, with the signed amount (+ credit for the visitor) and the running balance.
 *
 * @property int $id
 * @property int $wallet_id
 * @property int $wallet_account_id
 * @property int $journal_entry_id
 * @property int $ledger_posting_id
 * @property string $entry_type
 * @property int $amount
 * @property int $balance_after
 * @property Carbon $occurred_at
 */
class WalletLedgerLine extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $table = 'wallet_ledger';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['amount' => 'integer', 'balance_after' => 'integer', 'occurred_at' => 'datetime'];
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsTo<WalletAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(WalletAccount::class, 'wallet_account_id');
    }
}
