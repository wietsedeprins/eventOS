<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Resources;

use EventOS\Modules\Pos\Models\TerminalAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TerminalAssignment */
final class TerminalAssignmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'user' => $this->whenLoaded('user', fn () => ['id' => $this->user->uuid, 'name' => $this->user->name]),
            'point_of_sale' => $this->whenLoaded('pointOfSale', fn () => ['id' => $this->pointOfSale->uuid, 'name' => $this->pointOfSale->name]),
            'terminal' => $this->whenLoaded('terminal', fn () => $this->terminal !== null ? ['id' => $this->terminal->uuid, 'name' => $this->terminal->name] : null),
            'scope' => $this->terminal_id === null ? 'point_of_sale' : 'terminal',
            'active' => $this->revoked_at === null,
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'revoked_at' => $this->revoked_at?->toIso8601ZuluString(),
        ];
    }
}
