<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger\Models;

use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $organization_id
 * @property int|null $event_id
 * @property AccountCode $code
 * @property int|null $wallet_id
 * @property string $currency
 */
class LedgerAccount extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['code' => AccountCode::class];
    }

    public static function scopeKey(?int $eventId, AccountCode $code, ?int $walletId): string
    {
        return ($eventId ?? 0).':'.$code->value.':'.($walletId ?? 0);
    }
}
