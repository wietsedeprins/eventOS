<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Billing preparation for one customer and month. Never sent automatically: a Platform Admin
 * approves it, after which it is immutable and exported to the accounting system. A mistake
 * in an approved draft is corrected in a later period with an explicit adjustment line.
 *
 * @property int $id
 * @property string $uuid
 * @property string $period
 * @property string $status
 * @property string $currency
 * @property int $total
 * @property array<string, mixed> $basis
 * @property Carbon $generated_at
 * @property Carbon|null $approved_at
 * @property int|null $approved_by_user_id
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property string|null $external_reference
 * @property-read Collection<int, InvoiceDraftLine> $lines
 */
class InvoiceDraft extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const VOID = 'void';

    protected $guarded = ['id', 'uuid', 'organization_id', 'is_open'];

    protected function casts(): array
    {
        return [
            'total' => 'integer',
            'basis' => 'array',
            'generated_at' => 'datetime',
            'approved_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /** @return HasMany<InvoiceDraftLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceDraftLine::class)->orderBy('id');
    }

    public function isEditable(): bool
    {
        return $this->status === self::DRAFT;
    }
}
