<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Models;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Pos\Enums\SaleStatus;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A sale paid with a wallet at a terminal. Always linked to an organization, event, point of
 * sale, terminal and the journal entry that moved the money (journal_entry_id NOT NULL).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $point_of_sale_id
 * @property int $terminal_id
 * @property int $number
 * @property int $wallet_id
 * @property int|null $user_id
 * @property int $amount
 * @property int $vat_amount
 * @property int $deposit_amount
 * @property int $refunded_amount
 * @property string $currency
 * @property SaleStatus $status
 * @property string $idempotency_key
 * @property int $journal_entry_id
 * @property Carbon $created_at
 * @property-read Event $event
 * @property-read PointOfSale $pointOfSale
 * @property-read Terminal $terminal
 * @property-read Wallet $wallet
 * @property-read User|null $user
 * @property-read JournalEntry $journalEntry
 * @property-read Collection<int, SaleItem> $items
 * @property-read Collection<int, Refund> $refunds
 * @property string|null $request_hash
 */
class Sale extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['refunded_amount' => 0, 'status' => 'completed'];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'amount' => 'integer',
            'vat_amount' => 'integer',
            'deposit_amount' => 'integer',
            'refunded_amount' => 'integer',
            'status' => SaleStatus::class,
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<PointOfSale, $this> */
    public function pointOfSale(): BelongsTo
    {
        return $this->belongsTo(PointOfSale::class);
    }

    /** @return BelongsTo<Terminal, $this> */
    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class);
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return HasMany<SaleItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class)->orderBy('id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('id');
    }

    public function refundable(): int
    {
        return $this->amount - $this->refunded_amount;
    }
}
