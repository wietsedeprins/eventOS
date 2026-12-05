<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Wallet\Enums\MediumStatus;
use EventOS\Modules\Wallet\Enums\WalletStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A visitor's wallet for one event. Always tenant-bound; the balance lives in the ledger
 * (projection: WalletAccount, sub-ledger: WalletLedgerLine) and is never written from here.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $event_id
 * @property int $visitor_id
 * @property string $currency
 * @property WalletStatus $status
 * @property string|null $blocked_reason
 * @property Carbon $created_at
 * @property-read Event $event
 * @property-read Collection<int, WalletAccount> $accounts
 */
class Wallet extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id', 'status'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['status' => WalletStatus::class];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<Visitor, $this> */
    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    /** @return HasMany<WalletAccount, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(WalletAccount::class)->withoutGlobalScope(TenantScope::class);
    }

    /**
     * Balances from the projection (load `accounts` first when listing wallets).
     *
     * @return array{available: int, reserved_offline: int, version: int, as_of: Carbon}
     */
    public function balances(): array
    {
        $accounts = $this->accounts->keyBy('type');
        $available = $accounts->get(WalletAccount::AVAILABLE);
        $reserved = $accounts->get(WalletAccount::OFFLINE_RESERVED);
        $asOf = collect([$available?->updated_at, $reserved?->updated_at])->filter()->max() ?? $this->created_at;

        return [
            'available' => $available->balance ?? 0,
            'reserved_offline' => $reserved->balance ?? 0,
            'version' => ($available->version ?? 0) + ($reserved->version ?? 0),
            'as_of' => $asOf,
        ];
    }

    /** @return HasMany<WalletMedium, $this> */
    public function media(): HasMany
    {
        return $this->hasMany(WalletMedium::class)->withoutGlobalScope(TenantScope::class);
    }

    /**
     * At most one active QR medium per wallet (enforced by IssueQrCode under a row lock).
     *
     * @return HasOne<WalletMedium, $this>
     */
    public function activeQrMedium(): HasOne
    {
        return $this->hasOne(WalletMedium::class)->withoutGlobalScope(TenantScope::class)
            ->where('type', WalletMedium::TYPE_QR)
            ->where('status', MediumStatus::Active->value);
    }

    public function isBlocked(): bool
    {
        return $this->status === WalletStatus::Blocked;
    }

    public function isActive(): bool
    {
        return $this->status === WalletStatus::Active;
    }
}
