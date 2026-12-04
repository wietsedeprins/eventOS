<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Resources;

use EventOS\Modules\Identity\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Role */
final class RoleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'scope' => $this->scope->value,
            'description' => $this->description,
            'permissions' => $this->permissionKeys(),
        ];
    }
}
