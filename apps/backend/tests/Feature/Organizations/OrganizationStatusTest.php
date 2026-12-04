<?php

namespace Tests\Feature\Organizations;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use Tests\TestCase;

class OrganizationStatusTest extends TestCase
{
    public function test_a_pending_organization_is_fully_usable_for_setup(): void
    {
        $organization = $this->organization(OrganizationStatus::Pending);
        $admin = $this->member($organization);

        $this->actingAsUser($admin)->patchJson($this->orgUrl($organization), ['name' => 'Setup'])->assertOk();
        $this->postJson($this->orgUrl($organization, 'events'), ['name' => 'Editie 1', 'starts_at' => '2027-07-01T12:00:00Z', 'ends_at' => '2027-07-03T23:00:00Z'])->assertCreated();
    }

    public function test_a_suspended_organization_is_read_only(): void
    {
        $organization = $this->organization(OrganizationStatus::Suspended);
        $admin = $this->member($organization);
        $this->actingAsUser($admin);

        $this->getJson($this->orgUrl($organization))->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->getJson($this->orgUrl($organization, 'events'))->assertOk();
        $this->getJson($this->orgUrl($organization, 'members'))->assertOk();

        $this->patchJson($this->orgUrl($organization), ['name' => 'X'])
            ->assertForbidden()->assertJsonPath('code', 'organization_suspended');
        $this->postJson($this->orgUrl($organization, 'events'), ['name' => 'X', 'starts_at' => '2027-07-01', 'ends_at' => '2027-07-02'])
            ->assertForbidden()->assertJsonPath('code', 'organization_suspended');
        $this->postJson($this->orgUrl($organization, 'invitations'), ['email' => 'a@b.be', 'role' => 'staff'])->assertForbidden();
    }

    public function test_a_closed_organization_only_exposes_its_own_record(): void
    {
        $organization = $this->organization(OrganizationStatus::Closed);
        $admin = $this->member($organization);
        $this->actingAsUser($admin);

        $this->getJson($this->orgUrl($organization))->assertOk()->assertJsonPath('data.status', 'closed');
        $this->getJson($this->orgUrl($organization, 'events'))->assertForbidden()->assertJsonPath('code', 'organization_closed');
        $this->getJson($this->orgUrl($organization, 'members'))->assertForbidden();
        $this->patchJson($this->orgUrl($organization), ['name' => 'X'])->assertForbidden();
    }

    public function test_platform_admin_drives_the_status_lifecycle(): void
    {
        $organization = $this->organization(OrganizationStatus::Pending);
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAsUser($admin);
        $url = self::API."/admin/organizations/{$organization->uuid}/status";

        $this->postJson($url, ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson($url, ['status' => 'suspended'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson($url, ['status' => 'suspended', 'reason' => 'Openstaande factuur'])->assertOk()
            ->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.status_reason', 'Openstaande factuur');
        $this->postJson($url, ['status' => 'pending'])->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
        $this->postJson($url, ['status' => 'active'])->assertOk();
        $this->postJson($url, ['status' => 'closed', 'reason' => 'Contract beëindigd'])->assertOk();
        $this->postJson($url, ['status' => 'active'])->assertStatus(409);

        $log = AuditLog::query()->where('action', 'organization.status_changed')->orderBy('id')->get();
        $this->assertCount(4, $log);
        $this->assertSame($organization->id, $log[0]->organization_id);
        $this->assertSame(['from' => 'pending', 'to' => 'active', 'reason' => null], $log[0]->metadata);
    }

    public function test_organization_admins_cannot_change_their_own_status(): void
    {
        $organization = $this->organization(OrganizationStatus::Suspended);
        $admin = $this->member($organization);

        $this->actingAsUser($admin)
            ->patchJson($this->orgUrl($organization), ['status' => 'active'])
            ->assertForbidden();
        $this->postJson(self::API."/admin/organizations/{$organization->uuid}/status", ['status' => 'active'])->assertNotFound();

        $this->assertSame(OrganizationStatus::Suspended, $organization->fresh()->status);
    }
}
