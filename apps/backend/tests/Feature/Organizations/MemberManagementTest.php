<?php

namespace Tests\Feature\Organizations;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Events\Models\EventUser;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use Tests\TestCase;

class MemberManagementTest extends TestCase
{
    public function test_admin_and_event_manager_can_list_members_but_staff_cannot(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $manager = $this->member($organization, SystemRoles::EVENT_MANAGER);
        $staff = $this->member($organization, SystemRoles::STAFF);

        $this->actingAsUser($admin)->getJson($this->orgUrl($organization, 'members'))
            ->assertOk()->assertJsonCount(3, 'data')->assertJsonStructure(['data' => [['id', 'user' => ['id', 'name', 'email'], 'role', 'status']], 'meta' => ['next_cursor']]);
        $this->actingAsUser($manager)->getJson($this->orgUrl($organization, 'members'))->assertOk();
        $this->actingAsUser($staff)->getJson($this->orgUrl($organization, 'members'))->assertForbidden();
    }

    public function test_admin_can_change_role_and_status_of_a_member(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $staff = $this->member($organization, SystemRoles::STAFF);
        $membership = $this->membershipOf($organization, $staff);

        $this->actingAsUser($admin)
            ->patchJson($this->orgUrl($organization, "members/{$membership->uuid}"), ['role' => SystemRoles::EVENT_MANAGER])
            ->assertOk()->assertJsonPath('data.role', SystemRoles::EVENT_MANAGER);

        $this->patchJson($this->orgUrl($organization, "members/{$membership->uuid}"), ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');

        $log = AuditLog::query()->where('action', 'member.updated')->orderBy('id')->get();
        $this->assertSame(['from' => 'staff', 'to' => 'event_manager'], $log[0]->metadata['role']);
        $this->assertSame(['from' => 'active', 'to' => 'suspended'], $log[1]->metadata['status']);
    }

    public function test_event_roles_cannot_be_assigned_as_organization_role(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $staff = $this->membershipOf($organization, $this->member($organization, SystemRoles::STAFF));

        $this->actingAsUser($admin)
            ->patchJson($this->orgUrl($organization, "members/{$staff->uuid}"), ['role' => SystemRoles::EVENT_EVENT_MANAGER])
            ->assertStatus(422)->assertJsonValidationErrors('role');
    }

    public function test_non_admins_cannot_change_members(): void
    {
        $organization = $this->organization();
        $this->member($organization);
        $manager = $this->member($organization, SystemRoles::EVENT_MANAGER);
        $staff = $this->membershipOf($organization, $this->member($organization, SystemRoles::STAFF));

        $this->actingAsUser($manager)
            ->patchJson($this->orgUrl($organization, "members/{$staff->uuid}"), ['role' => SystemRoles::ORGANIZATION_ADMIN])
            ->assertForbidden();

        // Privilege escalation of oneself is not possible either.
        $own = $this->membershipOf($organization, $manager);
        $this->patchJson($this->orgUrl($organization, "members/{$own->uuid}"), ['role' => SystemRoles::ORGANIZATION_ADMIN])
            ->assertForbidden();
        $this->assertSame(SystemRoles::EVENT_MANAGER, $own->fresh()->role->key);
    }

    public function test_the_last_admin_cannot_be_demoted_suspended_or_removed(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $own = $this->membershipOf($organization, $admin);
        $this->actingAsUser($admin);

        $this->patchJson($this->orgUrl($organization, "members/{$own->uuid}"), ['role' => SystemRoles::STAFF])
            ->assertStatus(409)->assertJsonPath('code', 'last_admin');
        $this->deleteJson($this->orgUrl($organization, "members/{$own->uuid}"))
            ->assertStatus(409)->assertJsonPath('code', 'last_admin');

        // With a second admin, the first may step down.
        $second = $this->member($organization);
        $this->patchJson($this->orgUrl($organization, "members/{$own->uuid}"), ['role' => SystemRoles::STAFF])->assertOk();

        // ... but the second, now last, admin cannot be suspended.
        $secondMembership = $this->membershipOf($organization, $second);
        $this->actingAsUser($second)
            ->patchJson($this->orgUrl($organization, "members/{$secondMembership->uuid}"), ['status' => 'suspended'])
            ->assertStatus(409);
    }

    public function test_suspending_a_suspended_admins_peer_keeps_at_least_one_active_admin(): void
    {
        $organization = $this->organization();
        $a = $this->member($organization);
        $b = $this->member($organization);
        $this->actingAsUser($a)
            ->patchJson($this->orgUrl($organization, 'members/'.$this->membershipOf($organization, $b)->uuid), ['status' => 'suspended'])
            ->assertOk();

        // b is suspended, so a is the last *active* admin.
        $this->patchJson($this->orgUrl($organization, 'members/'.$this->membershipOf($organization, $a)->uuid), ['role' => SystemRoles::STAFF])
            ->assertStatus(409)->assertJsonPath('code', 'last_admin');
    }

    public function test_members_cannot_change_their_own_status(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $this->member($organization);

        $this->actingAsUser($admin)
            ->patchJson($this->orgUrl($organization, 'members/'.$this->membershipOf($organization, $admin)->uuid), ['status' => 'suspended'])
            ->assertStatus(409)->assertJsonPath('code', 'cannot_change_own_status');
    }

    public function test_a_suspended_member_loses_access(): void
    {
        $organization = $this->organization();
        $user = $this->member($organization, SystemRoles::EVENT_MANAGER, status: MembershipStatus::Suspended);

        $this->actingAsUser($user)->getJson($this->orgUrl($organization))
            ->assertForbidden()->assertJsonPath('code', 'membership_suspended');
        $this->getJson($this->orgUrl($organization, 'events'))->assertForbidden();
    }

    public function test_admin_can_remove_a_member_and_event_assignments_are_removed_too(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $staff = $this->member($organization, SystemRoles::STAFF);
        $event = $this->event($organization);
        $this->assign($event, $staff);

        $membership = $this->membershipOf($organization, $staff);
        $this->actingAsUser($admin)->deleteJson($this->orgUrl($organization, "members/{$membership->uuid}"))->assertNoContent();

        $this->assertFalse(Membership::acrossTenants()->whereKey($membership->id)->exists());
        $this->assertFalse(EventUser::acrossTenants()->where('user_id', $staff->id)->exists());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'member.removed', 'subject_uuid' => $membership->uuid]);

        $this->actingAsUser($staff)->getJson($this->orgUrl($organization))->assertNotFound();
    }

    public function test_a_member_can_leave_but_staff_cannot_remove_others(): void
    {
        $organization = $this->organization();
        $this->member($organization);
        $staff = $this->member($organization, SystemRoles::STAFF);
        $other = $this->membershipOf($organization, $this->member($organization, SystemRoles::STAFF));

        $this->actingAsUser($staff)->deleteJson($this->orgUrl($organization, "members/{$other->uuid}"))->assertForbidden();
        $this->deleteJson($this->orgUrl($organization, 'members/'.$this->membershipOf($organization, $staff)->uuid))->assertNoContent();
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'member.left']);
    }
}
