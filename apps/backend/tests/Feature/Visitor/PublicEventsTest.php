<?php

namespace Tests\Feature\Visitor;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use Tests\TestCase;

class PublicEventsTest extends TestCase
{
    public function test_only_published_and_live_events_of_active_organizations_are_listed(): void
    {
        $active = $this->organization();
        $suspended = $this->organization(OrganizationStatus::Suspended);

        $published = $this->event($active, ['name' => 'Gepubliceerd', 'visitor_info' => 'Deuren open om 14u'], EventStatus::Published);
        $live = $this->event($active, ['name' => 'Live'], EventStatus::Live);
        $this->event($active, ['name' => 'Concept'], EventStatus::Draft);
        $this->event($active, ['name' => 'Geannuleerd'], EventStatus::Cancelled);
        $this->event($suspended, ['name' => 'Geschorst'], EventStatus::Published);

        $response = $this->getJson(self::API.'/public/events')->assertOk();

        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Gepubliceerd', 'Live'], $names);

        $this->getJson(self::API.'/public/events/'.$published->uuid)->assertOk()
            ->assertJsonPath('data.visitor_info', 'Deuren open om 14u')
            ->assertJsonPath('data.organizer.id', $active->uuid)
            ->assertJsonStructure(['data' => ['branding' => ['primary_color', 'accent_color', 'logo_url'], 'location']])
            ->assertJsonMissingPath('data.created_by_user_id')
            ->assertJsonMissingPath('data.abilities');
        $this->getJson(self::API.'/public/events/'.$live->uuid)->assertOk();
    }

    public function test_hidden_events_are_404(): void
    {
        $org = $this->organization();
        $draft = $this->event($org, [], EventStatus::Draft);
        $other = $this->event($this->organization(OrganizationStatus::Pending), [], EventStatus::Published);

        $this->getJson(self::API.'/public/events/'.$draft->uuid)->assertNotFound();
        $this->getJson(self::API.'/public/events/'.$other->uuid)->assertNotFound();
        $this->getJson(self::API.'/public/events/niet-een-uuid')->assertNotFound();
    }

    public function test_events_can_be_searched(): void
    {
        $org = $this->organization();
        $this->event($org, ['name' => 'Jazz aan de Leie', 'city' => 'Gent'], EventStatus::Published);
        $this->event($org, ['name' => 'Rockweekend', 'city' => 'Hasselt'], EventStatus::Published);

        $this->getJson(self::API.'/public/events?q=hasselt')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Rockweekend');
    }

    public function test_the_snapshot_public_key_is_published(): void
    {
        $this->getJson(self::API.'/public/keys')->assertOk()
            ->assertJsonPath('data.0.algorithm', 'Ed25519')
            ->assertJsonStructure(['data' => [['key_id', 'public_key', 'use']]]);
    }
}
