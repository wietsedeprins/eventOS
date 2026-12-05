<?php

declare(strict_types=1);

namespace EventOS\Modules\Privacy\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET admin/privacy/access-log – the access register, filtered by subject or organization, for
 * answering a data subject's or supervisory authority's question (docs/GDPR.md §5).
 */
final class AdminAccessLogController
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject_type' => ['sometimes', 'in:visitor,user'],
            'subject' => ['sometimes', 'uuid'],
            'organization' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $rows = DB::table('personal_data_access_logs as l')
            ->leftJoin('organizations as o', 'o.id', '=', 'l.organization_id')
            ->leftJoin('users as u', function ($join): void {
                $join->on('u.id', '=', 'l.actor_id')->where('l.actor_type', '=', 'user');
            })
            ->when($data['subject_type'] ?? null, fn ($q, $t) => $q->where('l.subject_type', $t))
            ->when($data['subject'] ?? null, fn ($q, $s) => $q->where('l.subject_uuid', $s))
            ->when($data['organization'] ?? null, fn ($q, $o) => $q->where('o.uuid', $o))
            ->orderByDesc('l.id')
            ->limit((int) ($data['limit'] ?? 100))
            ->get(['l.subject_type', 'l.subject_uuid', 'l.action', 'l.context', 'l.records', 'l.occurred_at', 'o.uuid as organization_id', 'o.name as organization_name', 'u.uuid as actor_id', 'u.name as actor_name']);

        return response()->json(['data' => $rows->map(fn ($r) => [
            'subject' => ['type' => $r->subject_type, 'id' => $r->subject_uuid],
            'action' => $r->action,
            'context' => $r->context,
            'records' => (int) $r->records,
            'organization' => $r->organization_id === null ? null : ['id' => $r->organization_id, 'name' => $r->organization_name],
            'actor' => $r->actor_id === null ? null : ['id' => $r->actor_id, 'name' => $r->actor_name],
            'occurred_at' => Carbon::parse($r->occurred_at)->toIso8601ZuluString(),
        ])->values()]);
    }
}
