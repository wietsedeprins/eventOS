<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Resources;

use EventOS\Modules\Identity\Models\Visitor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Visitor */
final class VisitorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'email' => $this->email,
            'locale' => $this->locale,
            'email_verified' => $this->email_verified_at !== null,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
