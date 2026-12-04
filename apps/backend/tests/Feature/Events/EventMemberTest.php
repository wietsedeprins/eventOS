<?php

namespace Tests\Feature\Events;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Events\Models\EventUser;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use Tests\TestCase;

class EventMemberTest extends TestCase
{
    public function test_admin_can_assign_update_and_remove_event_members(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $staff = $this->member($organization, SystemRoles::STAFF);
        $event = $this->event($organization);
        $base = $this->orgUrl($organization, "events/{$event->uuid}/members");
        $this->actingAsUser($admin);

        $id = $this->postJson($base, ['user' => $staff->uuid, 'role' => SystemRoles::EVENT_STAFF])
            ->assertCreated()->assertJsonPath('data.user.id', $staff->uuid)->assertJsonPath('data.role', SystemRoles::EVENT_STAFF)
            ->json('data.id');

        $this->postJson($base, ['user' => $staff->uuid, 'role' => SystemRoles::EVENT_STAFF])
            ->assertStatus(409)->assertJsonPath('code', 'already_assigned');

        $this->getJson($base)->assertOk()->assertJsonCount(1, 'data');

        $this->patchJson("{$base}/{$id}", ['role' => SystemRoles::EVENT_EVENT_MANAGER])
            ->assertOk()->assertJsonPath('data.role', SystemRoles::EVENT_EVENT_MANAGER);

        $this->deleteJson("{$base}/{$id}")->assertNoContent();
        $this->assertSame(0, EventUser::acrossTenants()->count());

        foreach (['event_member.added', 'event_member.updated', 'event_member.removed'] as $action) {
            $this->assertDatabaseHas(AuditLog::class, ['action' => $action, 'organization_id' => $organization->id]);
        }
    }

    public function test_organization_roles_cannot_be_used_as_event_roles(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $staff = $this->member($organization, SystemRoles::STAFF);
        $event = $this->event($organization);

        $this->actingAsUser($admin)
            ->postJson($this->orgUrl($organization, "events/{$event->uuid}/members"), ['user' => $staff->uuid, 'role' => SystemRoles::ORGANIZATION_ADMIN])
            ->assertStatus(422)->assertJsonValidationErrors('role');
    }

    public function test_only_active_members_of_the_organization_can_be_assigned(): void
    {
        $organization = $this->organization();
        $other = $this->organization();
        $admin = $this->member($organization);
        $outsider = $this->member($other, SystemRoles::STAFF);
        $suspended = $this->member($organization, SystemRoles::STAFF, status: MembershipStatus::Suspended);
        $event = $this->event($organization);
        $url = $this->orgUrl($organization, "events/{$event->uuid}/members");
        $this->actingAsUser($admin);

        $this->postJson($url, ['user' => $outsider->uuid, 'role' => SystemRoles::EVENT_STAFF])->assertStatus(422)->assertJsonValidationErrors('user');
        $this->postJson($url, ['user' => $suspended->uuid, 'role' => SystemRoles::EVENT_STAFF])->assertStatus(422);
        $this->postJson($url, ['user' => '0193a5c2-7b1e-7cc1-9f3e-2a1b4c5d6e7f', 'role' => SystemRoles::EVENT_STAFF])->assertStatus(422);
        $this->assertSame(0, EventUser::acrossTenants()->count());
    }

    public function test_an_event_level_manager_manages_the_team_but_event_staff_cannot(): void
    {
        $organization = $this->organization();
        $lead = $this->member($organization, SystemRoles::STAFF);
        $colleague = $this->member($organization, SystemRoles::STAFF);
        $newcomer = $this->member($organization, SystemRoles::STAFF);
        $event = $this->event($organization);
        $this->assign($event, $lead, SystemRoles::EVENT_EVENT_MANAGER);
        $this->assign($event, $colleague, SystemRoles::EVENT_STAFF);
        $url = $this->orgUrl($organization, "events/{$event->uuid}/members");

        $this->actingAsUser($colleague)->getJson($url)->assertForbidden();
        $this->postJson($url, ['user' => $newcomer->uuid, 'role' => SystemRoles::EVENT_STAFF])->assertForbidden();

        $this->actingAsUser($lead)->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->postJson($url, ['user' => $newcomer->uuid, 'role' => SystemRoles::EVENT_STAFF])->assertCreated();
    }

    public function test_event_member_routes_reject_assignments_of_another_event(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $staff = $this->member($organization, SystemRoles::STAFF);
        $eventA = $this->event($organization);
        $eventB = $this->event($organization);
        $assignmentOnB = $this->assign($eventB, $staff);

        $this->actingAsUser($admin)
            ->deleteJson($this->orgUrl($organization, "events/{$eventA->uuid}/members/{$assignmentOnB->uuid}"))
            ->assertNotFound();
        $this->assertTrue(EventUser::acrossTenants()->whereKey($assignmentOnB->id)->exists());
    }
}
