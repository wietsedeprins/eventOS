<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Models;

use EventOS\Shared\Models\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $uuid
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property int $price_monthly
 * @property string $currency
 * @property int $trial_days
 * @property array<string, int>|null $limits
 * @property list<string>|null $modules
 * @property int $transaction_fee_bps
 * @property int $sort_order
 * @property bool $is_default
 * @property bool $is_active
 */
class Plan extends Model
{
    use HasPublicUuid;

    protected $fillable = ['key', 'name', 'description', 'price_monthly', 'currency', 'trial_days', 'limits', 'modules', 'transaction_fee_bps', 'sort_order', 'is_default', 'is_active'];

    protected function casts(): array
    {
        return [
            'price_monthly' => 'integer',
            'trial_days' => 'integer',
            'limits' => 'array',
            'modules' => 'array',
            'transaction_fee_bps' => 'integer',
            'sort_order' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'key';
    }
}
