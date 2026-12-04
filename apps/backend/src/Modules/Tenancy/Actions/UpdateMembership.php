<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Enums\RoleScope;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

final class UpdateMembership
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Membership $membership, User $actor, ?Role $role, ?MembershipStatus $status): Membership
    {
        if ($role !== null && $role->scope !== RoleScope::Organization) {
            throw new DomainRuleViolation('invalid_role', 'Deze rol kan niet op organisatieniveau toegekend worden.', 422);
        }

        if ($status !== null && $membership->user_id === $actor->id && $status !== $membership->status) {
            throw new DomainRuleViolation('cannot_change_own_status', 'Je kan je eigen status niet wijzigen.');
        }

        return DB::transaction(function () use ($membership, $role, $status): Membership {
            /** @var Membership $locked */
            $locked = Membership::query()->with('role')->lockForUpdate()->findOrFail($membership->id);
            $original = ['role' => $locked->role->key, 'status' => $locked->status->value];

            $losesAdmin = $locked->isAdmin() && $locked->isActive() && (
                ($role !== null && $role->key !== SystemRoles::ORGANIZATION_ADMIN)
                || ($status === MembershipStatus::Suspended)
            );

            if ($losesAdmin) {
                LastAdminGuard::ensureAnotherActiveAdmin($locked);
            }

            if ($role !== null) {
                $locked->role()->associate($role);
            }
            if ($status !== null) {
                $locked->status = $status;
            }
            $locked->save();
            $locked->load('role', 'user');

            $changes = array_filter([
                'role' => $original['role'] !== $locked->role->key ? ['from' => $original['role'], 'to' => $locked->role->key] : null,
                'status' => $original['status'] !== $locked->status->value ? ['from' => $original['status'], 'to' => $locked->status->value] : null,
            ]);

            if ($changes !== []) {
                $this->audit->record('member.updated', $locked, $changes + ['user' => $locked->user->uuid]);
            }

            return $locked;
        });
    }
}
