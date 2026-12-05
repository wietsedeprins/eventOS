<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Tenancy\Actions\CreateOrganization;
use EventOS\Modules\Tenancy\Http\Middleware\ResolveOrganization;
use EventOS\Modules\Tenancy\Http\Requests\StoreOrganizationRequest;
use EventOS\Modules\Tenancy\Http\Requests\UpdateOrganizationRequest;
use EventOS\Modules\Tenancy\Http\Resources\OrganizationResource;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class OrganizationController
{
    /** GET /me/organizations – all organizations of the authenticated user (multi-organization support). */
    public function mine(Request $request): JsonResponse
    {
        $memberships = Membership::acrossTenants()
            ->with(['organization.branding', 'role'])
            ->where('user_id', $request->user()->id)
            // On a customer's own portal domain, only that organization is offered.
            ->when($request->attributes->get(ResolveOrganization::CUSTOM_DOMAIN_ATTRIBUTE), fn ($q, $id) => $q->where('organization_id', (int) $id))
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $memberships->map(fn (Membership $m) => [
                'organization' => OrganizationResource::make($m->organization)->resolve($request),
                'membership' => [
                    'id' => $m->uuid,
                    'role' => $m->role->key,
                    'status' => $m->status->value,
                    'permissions' => $m->isActive() ? $m->role->permissionKeys() : [],
                ],
            ])->values(),
        ]);
    }

    public function store(StoreOrganizationRequest $request, CreateOrganization $create): JsonResponse
    {
        $user = $request->user();
        $organization = $create->handle($request->validated(), $user, owner: $user);

        return OrganizationResource::make($organization->refresh())->response()->setStatusCode(201);
    }

    public function show(Organization $organization): OrganizationResource
    {
        Gate::authorize('view', $organization);

        return OrganizationResource::make($organization->load('branding'));
    }

    public function update(UpdateOrganizationRequest $request, Organization $organization, AuditLogger $audit): OrganizationResource
    {
        DB::transaction(function () use ($request, $organization, $audit): void {
            $original = $organization->getOriginal();
            $organization->fill($request->validated())->save();

            if ($organization->wasChanged()) {
                $audit->record('organization.updated', $organization, AuditLogger::diff($original, $organization));
            }
        });

        return OrganizationResource::make($organization);
    }
}
