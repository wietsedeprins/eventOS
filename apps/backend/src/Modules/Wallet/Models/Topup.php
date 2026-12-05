<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Modules\Wallet\Enums\TopupStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $wallet_id
 * @property string $channel
 * @property int $amount
 * @property string $currency
 * @property TopupStatus $status
 * @property string $idempotency_key
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 */
class Topup extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['status' => TopupStatus::class, 'amount' => 'integer', 'expires_at' => 'datetime'];
    }
}
