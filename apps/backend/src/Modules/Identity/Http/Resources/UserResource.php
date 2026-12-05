<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Resources;

use EventOS\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'email' => $this->email,
            'pos_pin_set' => $this->whenHas('pos_pin_hash', fn (?string $hash) => $hash !== null),
            'locale' => $this->locale,
            'status' => $this->status->value,
            'email_verified' => $this->email_verified_at !== null,
            // Only used for the user's own profile and the Platform Admin boundary.
            'is_platform_admin' => $this->is_platform_admin,
            'last_login_at' => $this->when($request->user()?->is_platform_admin, fn () => $this->last_login_at?->toIso8601ZuluString()),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
