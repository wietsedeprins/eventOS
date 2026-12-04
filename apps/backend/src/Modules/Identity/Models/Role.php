<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Models;

use EventOS\Modules\Identity\Enums\RoleScope;
use EventOS\Shared\Models\HasPublicUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $uuid
 * @property string $key
 * @property string $name
 * @property RoleScope $scope
 * @property string|null $description
 * @property bool $is_system
 * @property int $rank
 */
class Role extends Model
{
    use HasPublicUuid;

    protected $guarded = [];

    /** @var array<int, list<string>> */
    private static array $permissionCache = [];

    protected function casts(): array
    {
        return ['scope' => RoleScope::class, 'is_system' => 'boolean', 'rank' => 'integer'];
    }

    public function getRouteKeyName(): string
    {
        return 'key';
    }

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        return self::$permissionCache[$this->id] ??= $this->permissions()->pluck('key')->sort()->values()->all();
    }

    public function grants(string $permission): bool
    {
        return in_array($permission, $this->permissionKeys(), true);
    }

    public static function flushPermissionCache(): void
    {
        self::$permissionCache = [];
    }

    public static function findByKey(string $key): self
    {
        return self::query()->where('key', $key)->firstOrFail();
    }

    /** @param Builder<Role> $query */
    public function scopeOfScope(Builder $query, RoleScope $scope): void
    {
        $query->where('scope', $scope->value);
    }
}
