<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Modules\Events\Models\Event;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A sale paid with a wallet. The money side lives in the ledger (journal_entry_id); this row
 * keeps the receipt (lines) and how much of it has been refunded.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $wallet_id
 * @property int $amount
 * @property int $vat_amount
 * @property int $deposit_amount
 * @property int $refunded_amount
 * @property string $currency
 * @property list<array{description: string, quantity: int, unit_price: int, vat_rate: string, deposit: int, total: int, vat: int}> $lines
 * @property string $status
 * @property string $idempotency_key
 * @property string|null $point_of_sale
 * @property int $journal_entry_id
 * @property int|null $recorded_by_user_id
 * @property Carbon $created_at
 * @property-read Wallet $wallet
 * @property-read Event $event
 */
class Purchase extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const COMPLETED = 'completed';

    public const PARTIALLY_REFUNDED = 'partially_refunded';

    public const REFUNDED = 'refunded';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['refunded_amount' => 0, 'status' => self::COMPLETED];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'vat_amount' => 'integer',
            'deposit_amount' => 'integer',
            'refunded_amount' => 'integer',
            'lines' => 'array',
        ];
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScope(TenantScope::class);
    }
}
