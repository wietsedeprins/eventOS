<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * A processed sync batch. A resent batch (same uuid and content) gets the stored results back.
 *
 * @property int $id
 * @property string $uuid
 * @property int $local_server_id
 * @property string $request_hash
 * @property int $record_count
 * @property list<array<string, mixed>> $results
 */
class SyncBatch extends Model
{
    use BelongsToOrganization;

    protected $table = 'edge_sync_batches';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['results' => 'array', 'summary' => 'array', 'record_count' => 'integer'];
    }
}
