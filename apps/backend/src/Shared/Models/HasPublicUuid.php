<?php

declare(strict_types=1);

namespace EventOS\Shared\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Internal BIGINT primary key + public UUIDv7 in the `uuid` column.
 * Only the UUID is ever exposed outside the backend (API, URLs, logs for clients).
 *
 * @property string $uuid
 */
trait HasPublicUuid
{
    use HasUuids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
