<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Models;

use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One payment attempt at a provider, for one top-up. Holds no card data: only the
 * provider's reference and, after payment, the card brand and last four digits.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $wallet_id
 * @property int $topup_id
 * @property string $provider
 * @property string|null $provider_reference
 * @property int $amount
 * @property int $refunded_amount
 * @property string $currency
 * @property PaymentIntentStatus $status
 * @property string|null $checkout_url
 * @property array{brand?: string, last4?: string}|null $payment_method
 * @property string|null $failure_code
 * @property bool $requires_review
 * @property Carbon|null $succeeded_at
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property-read Topup $topup
 * @property-read Wallet $wallet
 */
class PaymentIntent extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['refunded_amount' => 0, 'requires_review' => false];

    protected function casts(): array
    {
        return [
            'status' => PaymentIntentStatus::class,
            'amount' => 'integer',
            'refunded_amount' => 'integer',
            'payment_method' => 'array',
            'requires_review' => 'boolean',
            'succeeded_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Topup, $this> */
    public function topup(): BelongsTo
    {
        return $this->belongsTo(Topup::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class)->withoutGlobalScope(TenantScope::class);
    }

    public function refundable(): int
    {
        return $this->status === PaymentIntentStatus::Succeeded ? $this->amount - $this->refunded_amount : 0;
    }
}
