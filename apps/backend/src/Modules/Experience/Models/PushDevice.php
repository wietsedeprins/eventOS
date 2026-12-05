<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Shared\Models\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An installation of the visitor app that can receive push notifications. Not tenant-scoped:
 * one installation follows events of many organizations, each through a PushSubscription
 * (which is tenant-scoped). Authenticated by a random secret only the app knows (stored as a
 * hash). No account, name or e-mail is linked to it.
 *
 * @property int $id
 * @property string $uuid
 * @property string $secret_hash
 * @property string $platform
 * @property string|null $token
 * @property string|null $token_hash
 * @property string $locale
 * @property string|null $app_version
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $token_invalid_at
 */
class PushDevice extends Model
{
    use HasPublicUuid;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['secret_hash', 'token', 'token_hash'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'last_seen_at' => 'datetime', 'token_invalid_at' => 'datetime'];
    }

    /** @return HasMany<PushSubscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class)->withoutGlobalScopes();
    }

    public function canReceive(): bool
    {
        return $this->token !== null && $this->token_invalid_at === null;
    }
}
