<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Resources;

use EventOS\Modules\Tenancy\Models\Invitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Invitation */
final class InvitationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'email' => $this->email,
            'role' => $this->role->key,
            'status' => $this->status(),
            'invited_by' => $this->invitedBy?->uuid,
            'expires_at' => $this->expires_at->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
