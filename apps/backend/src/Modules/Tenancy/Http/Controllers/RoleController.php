<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers;

use EventOS\Modules\Identity\Http\Resources\RoleResource;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class RoleController
{
    public function index(Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewRoles', $organization);

        return RoleResource::collection(Role::query()->orderBy('scope')->orderByDesc('rank')->get());
    }
}
