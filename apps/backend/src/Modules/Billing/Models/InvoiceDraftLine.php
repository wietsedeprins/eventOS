<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $invoice_draft_id
 * @property string $kind plan | transaction_fee | adjustment
 * @property string $description
 * @property string $quantity
 * @property int $unit_amount
 * @property int $amount
 * @property string|null $reason
 * @property int|null $created_by_user_id
 */
class InvoiceDraftLine extends Model
{
    public const PLAN = 'plan';

    public const TRANSACTION_FEE = 'transaction_fee';

    public const ADJUSTMENT = 'adjustment';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['unit_amount' => 'integer', 'amount' => 'integer'];
    }
}
