<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Authorization;

use EventOS\Modules\Identity\Models\Permission;
use EventOS\Modules\Identity\Models\Role;
use Illuminate\Support\Facades\DB;

/** Idempotently syncs the code-defined permissions and system roles to the database. */
final class RoleSynchronizer
{
    public function sync(): void
    {
        DB::transaction(function (): void {
            foreach (Permissions::all() as $key => $definition) {
                Permission::query()->updateOrCreate(
                    ['key' => $key],
                    ['scope' => $definition['scope'], 'description' => $definition['description']],
                );
            }

            Permission::query()->whereNotIn('key', array_keys(Permissions::all()))->delete();

            foreach (SystemRoles::all() as $key => $definition) {
                $role = Role::query()->firstOrNew(['key' => $key]);
                $role->fill([
                    'name' => $definition['name'],
                    'scope' => $definition['scope'],
                    'rank' => $definition['rank'],
                    'description' => $definition['description'],
                    'is_system' => true,
                ])->save();

                $role->permissions()->sync(
                    Permission::query()->whereIn('key', $definition['permissions'])->pluck('id')->all(),
                );
            }
        });

        Role::flushPermissionCache();
    }
}
