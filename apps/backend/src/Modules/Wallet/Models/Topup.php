<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Wallet\Enums\TopupStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
 * @property string|null $provider
 * @property string|null $failure_reason
 * @property int|null $journal_entry_id
 * @property int|null $created_by_user_id
 * @property Carbon $created_at
 * @property-read PaymentIntent|null $paymentIntent
 */
class Topup extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['status' => TopupStatus::class, 'amount' => 'integer', 'expires_at' => 'datetime'];
    }

    /** @return HasOne<PaymentIntent, $this> */
    public function paymentIntent(): HasOne
    {
        return $this->hasOne(PaymentIntent::class)->withoutGlobalScope(TenantScope::class);
    }
}
