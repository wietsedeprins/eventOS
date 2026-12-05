<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Models;

use EventOS\Shared\Models\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An app installation a visitor signed in on. Access tokens are named after it
 * (TOKEN_PREFIX + uuid) and refresh tokens belong to it, so revoking the device
 * signs that installation out completely.
 *
 * @property int $id
 * @property string $uuid
 * @property int $visitor_id
 * @property string $name
 * @property string $platform
 * @property string|null $app_version
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
class VisitorDevice extends Model
{
    use HasPublicUuid;

    public const TOKEN_PREFIX = 'visitor_device:';

    protected $fillable = ['name', 'platform', 'app_version'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Visitor, $this> */
    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    /** @return HasMany<VisitorRefreshToken, $this> */
    public function refreshTokens(): HasMany
    {
        return $this->hasMany(VisitorRefreshToken::class);
    }

    public function tokenName(): string
    {
        return self::TOKEN_PREFIX.$this->uuid;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
