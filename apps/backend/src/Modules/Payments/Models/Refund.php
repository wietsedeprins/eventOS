<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Models;

use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Enums\RefundType;
use EventOS\Modules\Wallet\Models\Purchase;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $wallet_id
 * @property RefundType $type
 * @property int|null $purchase_id
 * @property int|null $payment_intent_id
 * @property string $request_uuid
 * @property int $amount
 * @property string $currency
 * @property RefundStatus $status
 * @property string|null $reason
 * @property string|null $provider
 * @property string|null $provider_reference
 * @property string|null $failure_code
 * @property string $idempotency_key
 * @property int|null $journal_entry_id
 * @property int|null $settlement_journal_entry_id
 * @property string $requested_by_type
 * @property string $requested_by_uuid
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property-read Wallet $wallet
 * @property-read PaymentIntent|null $paymentIntent
 * @property-read Purchase|null $purchase
 */
class Refund extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'type' => RefundType::class,
            'status' => RefundStatus::class,
            'amount' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<PaymentIntent, $this> */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return BelongsTo<Purchase, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class)->withoutGlobalScope(TenantScope::class);
    }
}
