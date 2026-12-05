<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int|null $event_id
 * @property string $status
 * @property array<string, mixed> $totals
 * @property list<array<string, mixed>> $discrepancies
 * @property int $discrepancy_count
 * @property int|null $last_journal_entry_id
 * @property int|null $run_by_user_id
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 */
class FinancialReconciliation extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'totals' => 'array',
            'discrepancies' => 'array',
            'discrepancy_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
