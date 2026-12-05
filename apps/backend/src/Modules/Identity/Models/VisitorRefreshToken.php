<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $visitor_device_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $rotated_at
 * @property Carbon|null $revoked_at
 */
class VisitorRefreshToken extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'rotated_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<VisitorDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(VisitorDevice::class, 'visitor_device_id');
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
