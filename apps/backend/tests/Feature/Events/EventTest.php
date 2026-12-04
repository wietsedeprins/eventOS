<?php

namespace Tests\Feature\Events;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use Tests\TestCase;

class EventTest extends TestCase
{
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Zomerfestival 2027',
            'starts_at' => '2027-07-10T12:00:00Z',
            'ends_at' => '2027-07-12T23:00:00Z',
            'venue' => 'Park',
        ], $overrides);
    }

    public function test_admin_and_event_manager_can_create_events(): void
    {
        $organization = $this->organization(attributes: ['default_timezone' => 'Europe/Amsterdam', 'default_currency' => 'EUR']);

        foreach ([SystemRoles::ORGANIZATION_ADMIN, SystemRoles::EVENT_MANAGER] as $i => $role) {
            $user = $this->member($organization, $role);
            $response = $this->actingAsUser($user)
                ->postJson($this->orgUrl($organization, 'events'), $this->payload(['name' => "Editie {$i}"]))
                ->assertCreated()
                ->assertJsonPath('data.status', 'draft')
                ->assertJsonPath('data.timezone', 'Europe/Amsterdam')
                ->assertJsonPath('data.currency', 'EUR')
                ->assertJsonPath('data.slug', "editie-{$i}")
                ->assertJsonPath('data.starts_at', '2027-07-10T12:00:00Z');

            $event = Event::acrossTenants()->where('uuid', $response->json('data.id'))->sole();
            $this->assertSame($organization->id, $event->organization_id);
        }

        $this->assertSame(2, AuditLog::query()->where('action', 'event.created')->where('organization_id', $organization->id)->count());
    }

    public function test_staff_cannot_create_events(): void
    {
        $organization = $this->organization();
        $staff = $this->member($organization, SystemRoles::STAFF);

        $this->actingAsUser($staff)->postJson($this->orgUrl($organization, 'events'), $this->payload())->assertForbidden();
    }

    public function test_event_dates_are_validated(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $this->actingAsUser($admin);

        $this->postJson($this->orgUrl($organization, 'events'), $this->payload(['ends_at' => '2027-07-01T00:00:00Z']))
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');

        $event = $this->event($organization, ['starts_at' => '2027-07-10 12:00:00', 'ends_at' => '2027-07-12 12:00:00']);
        $this->patchJson($this->orgUrl($organization, "events/{$event->uuid}"), ['starts_at' => '2027-08-01T00:00:00Z'])
            ->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $this->patchJson($this->orgUrl($organization, "events/{$event->uuid}"), ['ends_at' => '2027-07-01T00:00:00Z'])
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');
    }

    public function test_slugs_are_unique_within_but_not_across_organizations(): void
    {
        $a = $this->organization();
        $b = $this->organization();
        $adminA = $this->member($a);
        $adminB = $this->member($b);

        $this->actingAsUser($adminA)->postJson($this->orgUrl($a, 'events'), $this->payload(['slug' => 'zomer']))->assertCreated();
        $this->postJson($this->orgUrl($a, 'events'), $this->payload(['slug' => 'zomer']))->assertStatus(422)->assertJsonValidationErrors('slug');
        $this->actingAsUser($adminB)->postJson($this->orgUrl($b, 'events'), $this->payload(['slug' => 'zomer']))->assertCreated();
    }

    public function test_staff_only_sees_events_they_are_assigned_to(): void
    {
        $organization = $this->organization();
        $staff = $this->member($organization, SystemRoles::STAFF);
        $assigned = $this->event($organization, ['name' => 'Toegewezen']);
        $other = $this->event($organization, ['name' => 'Niet toegewezen']);
        $this->assign($assigned, $staff, SystemRoles::EVENT_STAFF);

        $this->actingAsUser($staff)->getJson($this->orgUrl($organization, 'events'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assigned->uuid);

        $this->getJson($this->orgUrl($organization, "events/{$assigned->uuid}"))->assertOk();
        $this->getJson($this->orgUrl($organization, "events/{$other->uuid}"))->assertForbidden();
        $this->patchJson($this->orgUrl($organization, "events/{$assigned->uuid}"), ['name' => 'X'])->assertForbidden();
        $this->postJson($this->orgUrl($organization, "events/{$assigned->uuid}/status"), ['status' => 'published'])->assertForbidden();
    }

    public function test_event_manager_org_role_sees_and_manages_all_events(): void
    {
        $organization = $this->organization();
        $manager = $this->member($organization, SystemRoles::EVENT_MANAGER);
        $events = [$this->event($organization), $this->event($organization)];

        $this->actingAsUser($manager)->getJson($this->orgUrl($organization, 'events'))->assertOk()->assertJsonCount(2, 'data');
        $this->patchJson($this->orgUrl($organization, "events/{$events[1]->uuid}"), ['name' => 'Hernoemd'])->assertOk()->assertJsonPath('data.name', 'Hernoemd');
        $this->deleteJson($this->orgUrl($organization, "events/{$events[0]->uuid}"))->assertNoContent();
    }

    public function test_event_level_manager_can_manage_only_their_event(): void
    {
        $organization = $this->organization();
        $staff = $this->member($organization, SystemRoles::STAFF);
        $mine = $this->event($organization);
        $notMine = $this->event($organization);
        $this->assign($mine, $staff, SystemRoles::EVENT_EVENT_MANAGER);
        $this->actingAsUser($staff);

        $this->patchJson($this->orgUrl($organization, "events/{$mine->uuid}"), ['venue' => 'Nieuwe locatie'])->assertOk();
        $this->postJson($this->orgUrl($organization, "events/{$mine->uuid}/status"), ['status' => 'published'])->assertOk();
        $this->patchJson($this->orgUrl($organization, "events/{$notMine->uuid}"), ['venue' => 'X'])->assertForbidden();

        // Deleting is reserved to organization-level managers.
        $draft = $this->event($organization);
        $this->assign($draft, $staff, SystemRoles::EVENT_EVENT_MANAGER);
        $this->deleteJson($this->orgUrl($organization, "events/{$draft->uuid}"))->assertForbidden();
    }

    public function test_event_status_lifecycle(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $event = $this->event($organization);
        $url = $this->orgUrl($organization, "events/{$event->uuid}/status");
        $this->actingAsUser($admin);

        $this->postJson($url, ['status' => 'live'])->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
        foreach (['published', 'draft', 'published', 'live', 'closed', 'archived'] as $status) {
            $this->postJson($url, ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
        }
        $this->postJson($url, ['status' => 'draft'])->assertStatus(409);
        $this->postJson($url, ['status' => 'bogus'])->assertStatus(422);

        $this->assertSame(6, AuditLog::query()->where('action', 'event.status_changed')->where('subject_uuid', $event->uuid)->count());
    }

    public function test_closed_events_are_locked_and_only_drafts_can_be_deleted(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $closed = $this->event($organization, status: EventStatus::Closed);
        $published = $this->event($organization, status: EventStatus::Published);
        $draft = $this->event($organization);
        $this->actingAsUser($admin);

        $this->patchJson($this->orgUrl($organization, "events/{$closed->uuid}"), ['name' => 'X'])
            ->assertStatus(409)->assertJsonPath('code', 'event_locked');
        $this->deleteJson($this->orgUrl($organization, "events/{$published->uuid}"))
            ->assertStatus(409)->assertJsonPath('code', 'event_not_draft');

        $this->deleteJson($this->orgUrl($organization, "events/{$draft->uuid}"))->assertNoContent();
        $this->getJson($this->orgUrl($organization, "events/{$draft->uuid}"))->assertNotFound();
        $this->assertSoftDeleted(Event::acrossTenants()->withTrashed()->find($draft->id));
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'event.deleted', 'subject_uuid' => $draft->uuid]);
    }

    public function test_events_can_be_filtered_by_status(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $this->event($organization, status: EventStatus::Live);
        $this->event($organization);

        $this->actingAsUser($admin)->getJson($this->orgUrl($organization, 'events?status=live'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'live');
    }
}
