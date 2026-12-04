<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers;

use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Tenancy\Actions\RemoveMembership;
use EventOS\Modules\Tenancy\Actions\UpdateMembership;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Http\Requests\UpdateMemberRequest;
use EventOS\Modules\Tenancy\Http\Resources\MembershipResource;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class MemberController
{
    public function index(Request $request, Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewMembers', $organization);

        $members = Membership::query()
            ->with(['user', 'role'])
            ->orderBy('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return MembershipResource::collection($members);
    }

    public function update(UpdateMemberRequest $request, Organization $organization, Membership $member, UpdateMembership $update): MembershipResource
    {
        $role = $request->filled('role') ? Role::findByKey($request->string('role')->value()) : null;
        $status = $request->filled('status') ? MembershipStatus::from($request->string('status')->value()) : null;

        return MembershipResource::make($update->handle($member, $request->user(), $role, $status));
    }

    public function destroy(Request $request, Organization $organization, Membership $member, RemoveMembership $remove): Response
    {
        Gate::authorize('delete', $member);

        $remove->handle($member, $request->user());

        return response()->noContent();
    }
}
