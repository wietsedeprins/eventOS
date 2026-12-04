<?php

declare(strict_types=1);

namespace EventOS\Modules\Audit\Http\Controllers;

use EventOS\Modules\Audit\Http\Resources\AuditLogResource;
use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class AuditLogController
{
    /** Audit trail of the current organization only. */
    public function index(Request $request, Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewAuditLog', $organization);

        return $this->paginate($request, AuditLog::query()->with('actorUser')->where('organization_id', $organization->id));
    }

    /** Platform Admin: the full, cross-tenant audit trail. */
    public function adminIndex(Request $request): AnonymousResourceCollection
    {
        $request->validate(['organization' => ['sometimes', 'uuid']]);

        $query = AuditLog::query()->with(['actorUser', 'organization'])->when(
            $request->filled('organization'),
            fn (Builder $q) => $q->whereIn('organization_id', Organization::query()->select('id')->where('uuid', $request->string('organization')->value())),
        );

        return $this->paginate($request, $query);
    }

    /** @param Builder<AuditLog> $query */
    private function paginate(Request $request, Builder $query): AnonymousResourceCollection
    {
        $request->validate(['action' => ['sometimes', 'string', 'max:96']]);

        return AuditLogResource::collection(
            $query->when($request->filled('action'), fn (Builder $q) => $q->where('action', $request->string('action')->value()))
                ->orderByDesc('id')
                ->cursorPaginate(min((int) $request->integer('limit', 50), 200)),
        );
    }
}
