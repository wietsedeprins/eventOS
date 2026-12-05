<?php

declare(strict_types=1);

namespace EventOS\Modules\Privacy;

use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Access register for personal data (docs/GDPR.md §5). Records that a person saw personal data
 * of a visitor or user: never the data itself. Visitors get their own entries in their data
 * export, so they can see which organizer looked at their details.
 */
final class AccessLog
{
    public function __construct(private readonly Request $request, private readonly TenantContext $tenant) {}

    public function record(string $subjectType, ?string $subjectUuid, string $action, int $records = 1, ?int $organizationId = null): void
    {
        $actor = $this->request->user();

        DB::table('personal_data_access_logs')->insert([
            'organization_id' => $organizationId ?? ($this->tenant->has() ? $this->tenant->id() : null),
            'actor_type' => match (true) {
                $actor instanceof User => 'user',
                $actor instanceof Visitor => 'visitor',
                default => 'system',
            },
            'actor_id' => $actor instanceof User || $actor instanceof Visitor ? $actor->id : null,
            'subject_type' => $subjectType,
            'subject_uuid' => $subjectUuid,
            'action' => $action,
            'context' => mb_substr((string) ($this->request->route()?->getName() ?? (app()->runningInConsole() ? 'console' : $this->request->path())), 0, 120),
            'records' => $records,
            'ip' => $actor instanceof User ? $this->request->ip() : null,
            'occurred_at' => now(),
        ]);
    }
}
