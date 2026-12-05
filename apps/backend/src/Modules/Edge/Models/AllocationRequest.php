<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * Idempotency record of an allocation request: a retry returns the same allocations.
 *
 * @property int $local_server_id
 * @property string $idempotency_key
 * @property list<string> $allocation_uuids
 */
class AllocationRequest extends Model
{
    use BelongsToOrganization;

    protected $table = 'edge_allocation_requests';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['allocation_uuids' => 'array'];
    }
}
