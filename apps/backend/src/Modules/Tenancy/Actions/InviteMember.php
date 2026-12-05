<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Enums\RoleScope;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Tenancy\Notifications\InvitationNotification;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Saas\Entitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

final class InviteMember
{
    public const TOKEN_TTL_DAYS = 7;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Entitlements $entitlements,
    ) {}

    /** Must run inside the tenant context of $organization. */
    public function handle(Organization $organization, string $email, Role $role, ?User $inviter): Invitation
    {
        $email = mb_strtolower(trim($email));

        if ($role->scope !== RoleScope::Organization) {
            throw new DomainRuleViolation('invalid_role', 'Deze rol kan niet op organisatieniveau toegekend worden.', 422);
        }

        $token = Str::random(64);

        $invitation = DB::transaction(function () use ($organization, $email, $role, $inviter, $token): Invitation {
            $alreadyMember = Membership::query()
                ->whereHas('user', fn ($q) => $q->where('email', $email))
                ->exists();

            if ($alreadyMember) {
                throw new DomainRuleViolation('already_member', 'Deze persoon is al lid van de organisatie.');
            }

            // At most one open invitation per e-mail address: older ones are revoked.
            Invitation::query()
                ->where('email', $email)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            // An open invitation reserves a seat; accepting it later needs no new check.
            $this->entitlements->lockOrganization($organization->id);
            $this->entitlements->ensureWithinLimit($organization->id, Entitlements::LIMIT_MEMBERS);

            $invitation = Invitation::query()->create([
                'email' => $email,
                'role_id' => $role->id,
                'token_hash' => Invitation::hashToken($token),
                'invited_by_user_id' => $inviter?->id,
                'expires_at' => now()->addDays(self::TOKEN_TTL_DAYS),
            ]);

            $this->audit->record('invitation.created', $invitation, [
                'email' => $email,
                'role' => $role->key,
            ], $organization);

            return $invitation;
        });

        // Sent after the transaction committed, so no e-mail goes out for a rolled-back invitation.
        Notification::route('mail', $email)
            ->notify(new InvitationNotification(
                $organization->name,
                $role->name,
                $token,
                $invitation->expires_at,
                Branding::acrossTenants()->where('organization_id', $organization->id)->first(),
                $this->entitlements->hasModule($organization->id, Entitlements::MODULE_WHITE_LABEL),
            ));

        return $invitation;
    }
}
