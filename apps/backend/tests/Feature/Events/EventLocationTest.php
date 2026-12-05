<?php

namespace Tests\Feature\Events;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use Tests\TestCase;

class EventLocationTest extends TestCase
{
    public function test_events_store_a_full_location(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));

        $id = $this->postJson($this->orgUrl($org, 'events'), [
            'name' => 'Strandfestival', 'starts_at' => '2027-07-10T12:00:00Z', 'ends_at' => '2027-07-12T23:00:00Z',
            'venue' => 'Zeedijk', 'address_line' => 'Zeedijk 1', 'postal_code' => '8400', 'city' => 'Oostende',
            'country' => 'BE', 'latitude' => 51.2300, 'longitude' => 2.9100,
        ])->assertCreated()
            ->assertJsonPath('data.location.city', 'Oostende')
            ->assertJsonPath('data.location.latitude', 51.23)
            ->assertJsonPath('data.allowed_transitions', ['published', 'cancelled', 'archived'])
            ->json('data.id');

        $this->patchJson($this->orgUrl($org, "events/{$id}"), ['city' => 'Brugge', 'latitude' => null, 'longitude' => null])
            ->assertOk()->assertJsonPath('data.location.city', 'Brugge')->assertJsonPath('data.location.latitude', null);
    }

    public function test_location_is_validated(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $base = ['name' => 'X-fest', 'starts_at' => '2027-07-10T12:00:00Z', 'ends_at' => '2027-07-12T23:00:00Z'];

        $this->postJson($this->orgUrl($org, 'events'), $base + ['latitude' => 91, 'longitude' => 0])->assertJsonValidationErrors('latitude');
        $this->postJson($this->orgUrl($org, 'events'), $base + ['latitude' => 50])->assertJsonValidationErrors('longitude');
        $this->postJson($this->orgUrl($org, 'events'), $base + ['country' => 'belgie'])->assertJsonValidationErrors('country');
    }

    public function test_drafts_can_be_archived_and_archived_events_are_hidden_by_default(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $draft = $this->event($org, ['name' => 'Oud concept']);
        $this->event($org, ['name' => 'Actief']);

        $this->postJson($this->orgUrl($org, "events/{$draft->uuid}/status"), ['status' => 'archived'])
            ->assertOk()->assertJsonPath('data.status', 'archived')->assertJsonPath('data.is_editable', false);

        $this->getJson($this->orgUrl($org, 'events'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Actief');
        $this->getJson($this->orgUrl($org, 'events?include_archived=1'))->assertJsonCount(2, 'data');
        $this->getJson($this->orgUrl($org, 'events?status=archived'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Oud concept');
        $this->patchJson($this->orgUrl($org, "events/{$draft->uuid}"), ['name' => 'Toch niet'])->assertStatus(409);
    }

    public function test_published_events_must_be_cancelled_before_archiving(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $event = $this->event($org, [], EventStatus::Published);

        $this->postJson($this->orgUrl($org, "events/{$event->uuid}/status"), ['status' => 'archived'])
            ->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
    }

    public function test_events_can_be_searched(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $this->event($org, ['name' => 'Jazz in het park']);
        $this->event($org, ['name' => 'Rockweekend', 'city' => 'Werchter']);

        $this->getJson($this->orgUrl($org, 'events?search=jazz'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Jazz in het park');
        $this->getJson($this->orgUrl($org, 'events?search=werchter'))->assertJsonCount(1, 'data');
        $this->getJson($this->orgUrl($org, 'events?search=%25'))->assertJsonCount(0, 'data');
    }

    public function test_event_detail_lists_the_abilities_of_the_current_user(): void
    {
        $org = $this->organization();
        $event = $this->event($org);
        $manager = $this->member($org, SystemRoles::STAFF);
        $this->assign($event, $manager, SystemRoles::EVENT_EVENT_MANAGER);

        $this->actingAsUser($manager)->getJson($this->orgUrl($org, "events/{$event->uuid}"))
            ->assertOk()
            ->assertJsonPath('data.abilities', [
                'update' => true, 'change_status' => true, 'delete' => false, 'view_members' => true, 'manage_members' => true, 'manage_content' => true,
            ]);

        $this->getJson($this->orgUrl($org, 'events'))->assertJsonMissingPath('data.0.abilities');
    }
}
