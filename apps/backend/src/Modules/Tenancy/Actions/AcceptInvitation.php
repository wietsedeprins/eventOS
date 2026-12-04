<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class AcceptInvitation
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * Finds a pending invitation by its plain token (across tenants: the token is the credential).
     * Every invalid case returns the same error so tokens cannot be probed.
     */
    public function findPending(string $token, bool $lock = false): Invitation
    {
        $query = Invitation::acrossTenants()
            ->with(['organization', 'role'])
            ->where('token_hash', Invitation::hashToken($token));

        if ($lock) {
            $query->lockForUpdate();
        }

        $invitation = $query->first();

        if ($invitation === null || ! $invitation->isPending() || ! $invitation->organization->status->allowsWrites()) {
            throw new DomainRuleViolation('invitation_invalid', 'Deze uitnodiging is ongeldig of verlopen.', 404);
        }

        return $invitation;
    }

    public function handle(string $token, User $user): Membership
    {
        return DB::transaction(function () use ($token, $user): Membership {
            $invitation = $this->findPending($token, lock: true);

            if (! hash_equals($invitation->email, $user->email)) {
                throw new DomainRuleViolation('invitation_email_mismatch', 'Deze uitnodiging is voor een ander e-mailadres.', 403);
            }

            return $this->tenant->runAs($invitation->organization, function () use ($invitation, $user): Membership {
                if (Membership::query()->where('user_id', $user->id)->exists()) {
                    throw new DomainRuleViolation('already_member', 'Je bent al lid van deze organisatie.');
                }

                $membership = Membership::query()->create([
                    'user_id' => $user->id,
                    'role_id' => $invitation->role_id,
                    'status' => MembershipStatus::Active,
                    'invited_by_user_id' => $invitation->invited_by_user_id,
                    'joined_at' => now(),
                ]);

                $invitation->forceFill(['accepted_at' => now(), 'accepted_by_user_id' => $user->id])->save();

                // Accepting proves ownership of the e-mail address.
                if ($user->email_verified_at === null) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }

                $this->audit->record('invitation.accepted', $invitation, [
                    'membership' => $membership->uuid,
                    'role' => $invitation->role->key,
                ], $invitation->organization, $user);

                return $membership;
            });
        });
    }
}
