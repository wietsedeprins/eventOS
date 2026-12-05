<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Models;

use EventOS\Modules\Identity\Database\Factories\VisitorFactory;
use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Notifications\VisitorResetPasswordNotification;
use EventOS\Shared\Models\HasPublicUuid;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * A Visitor App account. Global identity (one account across organizers); wallets are
 * tenant-bound. Never a member of an organization and never authorized on organizer routes.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email
 * @property string $locale
 * @property UserStatus $status
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $last_login_at
 */
class Visitor extends Authenticatable
{
    /** @use HasFactory<VisitorFactory> */
    use HasApiTokens, HasFactory, HasPublicUuid, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'locale'];

    protected $hidden = ['password'];

    protected $attributes = ['status' => 'active', 'locale' => 'nl'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
        ];
    }

    protected static function newFactory(): VisitorFactory
    {
        return VisitorFactory::new();
    }

    /** @return Attribute<string, string> */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => mb_strtolower(trim($value)));
    }

    /** @return HasMany<VisitorDevice, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(VisitorDevice::class);
    }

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
        $this->notify(new VisitorResetPasswordNotification($token));
    }
}
