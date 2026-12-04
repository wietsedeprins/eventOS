<?php

declare(strict_types=1);

namespace EventOS\Modules\Audit\Http\Resources;

use EventOS\Modules\Audit\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AuditLog */
final class AuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'action' => $this->action,
            'actor' => ['type' => $this->actor_type, 'id' => $this->actor_uuid],
            'subject' => $this->subject_type !== null ? ['type' => $this->subject_type, 'id' => $this->subject_uuid] : null,
            'metadata' => $this->metadata,
            'ip' => $this->ip,
            'request_id' => $this->request_id,
            'created_at' => $this->created_at->toIso8601ZuluString('microsecond'),
        ];
    }
}
