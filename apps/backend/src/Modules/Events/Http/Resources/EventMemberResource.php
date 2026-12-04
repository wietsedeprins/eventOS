<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Resources;

use EventOS\Modules\Events\Models\EventUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EventUser */
final class EventMemberResource extends JsonResource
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
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
