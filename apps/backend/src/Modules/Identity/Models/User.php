<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Models;

use EventOS\Modules\Identity\Database\Factories\UserFactory;
use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Notifications\ResetPasswordNotification;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Shared\Models\HasPublicUuid;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email
 * @property string $locale
 * @property UserStatus $status
 * @property bool $is_platform_admin
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $last_login_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicUuid, Notifiable;

    /** Never mass-assignable: is_platform_admin, status, email_verified_at. */
    protected $fillable = ['name', 'email', 'password', 'locale'];

    protected $hidden = ['password', 'pos_pin_hash'];

    /** Defaults mirrored from the schema, so new instances are complete without a refresh. */
    protected $attributes = ['status' => 'active', 'locale' => 'nl', 'is_platform_admin' => false];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'pos_pin_changed_at' => 'datetime',
            'status' => UserStatus::class,
            'is_platform_admin' => 'boolean',
        ];
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /** @return Attribute<string, string> */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => mb_strtolower(trim($value)));
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /** "Remember me" cookies are not supported: sessions expire, tokens are short-lived. */
    public function getRememberTokenName(): string
    {
        return '';
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
