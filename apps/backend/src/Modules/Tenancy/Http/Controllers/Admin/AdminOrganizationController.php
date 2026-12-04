<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers\Admin;

use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Tenancy\Actions\ChangeOrganizationStatus;
use EventOS\Modules\Tenancy\Actions\CreateOrganization;
use EventOS\Modules\Tenancy\Actions\InviteMember;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Http\Requests\AdminStoreOrganizationRequest;
use EventOS\Modules\Tenancy\Http\Requests\ChangeOrganizationStatusRequest;
use EventOS\Modules\Tenancy\Http\Resources\InvitationResource;
use EventOS\Modules\Tenancy\Http\Resources\OrganizationResource;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** Platform Admin boundary: cross-tenant by design, protected by the platform.admin middleware. */
final class AdminOrganizationController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['sometimes', Rule::enum(OrganizationStatus::class)],
            'search' => ['sometimes', 'string', 'max:100'],
        ]);

        $organizations = Organization::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('slug', 'like', $term));
            })
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return OrganizationResource::collection($organizations);
    }

    public function show(Organization $organization): OrganizationResource
    {
        return OrganizationResource::make($organization);
    }

    /** Creates an organization and invites its first Organisatiebeheerder. */
    public function store(AdminStoreOrganizationRequest $request, CreateOrganization $create, InviteMember $invite, TenantContext $tenant): JsonResponse
    {
        $organization = $create->handle(Arr::except($request->validated(), 'owner_email'), $request->user());

        $invitation = $tenant->runAs($organization, fn () => $invite->handle(
            $organization,
            $request->string('owner_email')->value(),
            Role::findByKey(SystemRoles::ORGANIZATION_ADMIN),
            $request->user(),
        ));

        return response()->json([
            'data' => OrganizationResource::make($organization->refresh())->resolve($request),
            'owner_invitation' => InvitationResource::make($invitation->load(['role', 'invitedBy']))->resolve($request),
        ], 201);
    }

    public function changeStatus(ChangeOrganizationStatusRequest $request, Organization $organization, ChangeOrganizationStatus $change): OrganizationResource
    {
        return OrganizationResource::make($change->handle(
            $organization,
            OrganizationStatus::from($request->string('status')->value()),
            $request->input('reason'),
        ));
    }
}
