<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Resources;

use EventOS\Modules\Tenancy\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Membership */
final class MembershipResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'user' => [
                'id' => $this->user->uuid,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ],
            'role' => $this->role->key,
            'status' => $this->status->value,
            'joined_at' => $this->joined_at?->toIso8601ZuluString(),
        ];
    }
}
