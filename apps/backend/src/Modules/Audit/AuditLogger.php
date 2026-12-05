<?php

declare(strict_types=1);

namespace EventOS\Modules\Audit;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Writes audit records synchronously, inside the caller's DB transaction, so an
 * action and its audit record are committed (or rolled back) together.
 */
final class AuditLogger
{
    /** Attributes that must never end up in an audit record. */
    private const REDACTED = ['password', 'token', 'token_hash', 'remember_token', 'access_token', 'refresh_token', 'secret'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Request $request,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     * @param  Organization|false|null  $organization  null = from tenant context, false = platform-level
     */
    public function record(
        string $action,
        ?Model $subject = null,
        array $metadata = [],
        Organization|false|null $organization = null,
        User|Visitor|null $actor = null,
    ): AuditLog {
        $actor ??= $this->request->user();
        $actorType = match (true) {
            $actor instanceof User => 'user',
            $actor instanceof Visitor => 'visitor',
            default => 'system',
        };
        $organizationId = match (true) {
            $organization instanceof Organization => $organization->id,
            $organization === false => null,
            default => $this->tenant->has() ? $this->tenant->id() : null,
        };

        return AuditLog::query()->create([
            'organization_id' => $organizationId,
            'actor_type' => $actorType,
            'actor_user_id' => $actor instanceof User ? $actor->id : null,
            'actor_uuid' => $actor instanceof User || $actor instanceof Visitor ? $actor->uuid : null,
            'action' => $action,
            'subject_type' => $subject !== null ? Str::snake(class_basename($subject)) : null,
            'subject_uuid' => $subject?->getAttribute('uuid'),
            'metadata' => $metadata === [] ? null : $this->redact($metadata),
            'ip' => $this->request->ip(),
            'user_agent' => Str::limit((string) $this->request->userAgent(), 500, ''),
            'request_id' => $this->request->attributes->get('request_id'),
        ]);
    }

    /**
     * Changes of a model as ['field' => ['from' => x, 'to' => y]], for use as metadata.
     *
     * @param  array<string, mixed>  $original
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $original, Model $model): array
    {
        $changes = [];
        foreach ($model->getChanges() as $key => $value) {
            if ($key === 'updated_at') {
                continue;
            }
            $changes[$key] = ['from' => $original[$key] ?? null, 'to' => $value];
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, self::REDACTED, true)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
