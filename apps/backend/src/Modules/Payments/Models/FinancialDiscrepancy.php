<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A difference found by a reconciliation run (Sprint 8). Registered, never corrected
 * automatically; closed only by a person with a note (audited).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int|null $event_id
 * @property string $check_code
 * @property string|null $reference
 * @property string|null $expected
 * @property string|null $actual
 * @property string|null $note
 * @property int|null $difference
 * @property string $fingerprint
 * @property string $status
 * @property int $occurrences
 * @property int $first_reconciliation_id
 * @property int $last_reconciliation_id
 * @property Carbon $first_detected_at
 * @property Carbon $last_detected_at
 * @property Carbon|null $cleared_at
 * @property string|null $resolution
 * @property string|null $correction_reference
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by_user_id
 * @property string|null $resolution_note
 */
class FinancialDiscrepancy extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'difference' => 'integer',
            'occurrences' => 'integer',
            'first_detected_at' => 'datetime',
            'last_detected_at' => 'datetime',
            'cleared_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
