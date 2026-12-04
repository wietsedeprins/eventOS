<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\TokenIssuer;
use EventOS\Modules\Identity\Http\Resources\UserResource;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Actions\AcceptInvitation;
use EventOS\Modules\Tenancy\Actions\InviteMember;
use EventOS\Modules\Tenancy\Http\Requests\InvitationTokenRequest;
use EventOS\Modules\Tenancy\Http\Requests\InviteMemberRequest;
use EventOS\Modules\Tenancy\Http\Requests\RegisterWithInvitationRequest;
use EventOS\Modules\Tenancy\Http\Resources\InvitationResource;
use EventOS\Modules\Tenancy\Http\Resources\MembershipResource;
use EventOS\Modules\Tenancy\Http\Resources\OrganizationResource;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class InvitationController
{
    public function index(Request $request, Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('invite', $organization);

        $invitations = Invitation::query()
            ->with(['role', 'invitedBy'])
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->integer('limit', 50), 200));

        return InvitationResource::collection($invitations);
    }

    public function store(InviteMemberRequest $request, Organization $organization, InviteMember $invite): JsonResponse
    {
        $invitation = $invite->handle(
            $organization,
            $request->string('email')->value(),
            Role::findByKey($request->string('role')->value()),
            $request->user(),
        );

        return InvitationResource::make($invitation->load(['role', 'invitedBy']))->response()->setStatusCode(201);
    }

    public function destroy(Organization $organization, Invitation $invitation, AuditLogger $audit): Response
    {
        Gate::authorize('delete', $invitation);

        if (! $invitation->isPending()) {
            throw new DomainRuleViolation('invitation_not_pending', 'Enkel openstaande uitnodigingen kunnen ingetrokken worden.');
        }

        DB::transaction(function () use ($invitation, $audit): void {
            $invitation->forceFill(['revoked_at' => now()])->save();
            $audit->record('invitation.revoked', $invitation, ['email' => $invitation->email]);
        });

        return response()->noContent();
    }

    /** Public: show what an invitation is for (token in body, not in URL, to keep it out of logs). */
    public function preview(InvitationTokenRequest $request, AcceptInvitation $accept): JsonResponse
    {
        $invitation = $accept->findPending($request->string('token')->value());

        return response()->json(['data' => [
            'organization' => ['name' => $invitation->organization->name],
            'email' => $invitation->email,
            'role' => $invitation->role->key,
            'account_exists' => User::query()->where('email', $invitation->email)->exists(),
            'expires_at' => $invitation->expires_at->toIso8601ZuluString(),
        ]]);
    }

    /** Authenticated user accepts an invitation addressed to their own e-mail address. */
    public function accept(InvitationTokenRequest $request, AcceptInvitation $accept): JsonResponse
    {
        $membership = $accept->handle($request->string('token')->value(), $request->user());

        return response()->json(['data' => [
            'organization' => OrganizationResource::make($membership->organization)->resolve($request),
            'membership' => MembershipResource::make($membership->load(['user', 'role']))->resolve($request),
        ]], 201);
    }

    /** Public: create an account from an invitation (the token proves ownership of the e-mail address). */
    public function register(RegisterWithInvitationRequest $request, AcceptInvitation $accept, TokenIssuer $tokens, AuditLogger $audit): JsonResponse
    {
        $token = $request->string('token')->value();

        [$user, $membership] = DB::transaction(function () use ($request, $accept, $token, $audit): array {
            $invitation = $accept->findPending($token);

            if (User::query()->where('email', $invitation->email)->exists()) {
                throw new DomainRuleViolation('account_exists', 'Er bestaat al een account voor dit e-mailadres; meld je aan om de uitnodiging te aanvaarden.');
            }

            $user = User::query()->create([
                'name' => $request->string('name')->value(),
                'email' => $invitation->email,
                'password' => $request->string('password')->value(),
                'locale' => $invitation->organization->default_locale,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $audit->record('auth.registered', $user, ['via' => 'invitation'], false, $user);

            return [$user, $accept->handle($token, $user)];
        });

        return response()->json([
            'data' => [
                'user' => UserResource::make($user)->resolve($request),
                'organization' => OrganizationResource::make($membership->organization)->resolve($request),
                'membership' => MembershipResource::make($membership->load(['user', 'role']))->resolve($request),
            ],
            'auth' => $tokens->issue($user, $request->input('device_name')),
        ], 201);
    }
}
