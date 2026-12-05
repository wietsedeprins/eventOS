<?php

namespace Tests\Feature\WhiteLabel;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\WhiteLabel\Models\BrandedApp;

/** Branded apps: organizer requests, EventOS builds and publishes (docs/BRANDED-APPS.md). */
class BrandedAppTest extends WhiteLabelTestCase
{
    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->organization(attributes: ['name' => 'Rockfest vzw']);
        $this->admin = $this->member($this->org);
    }

    /** A requested app with an organization icon. */
    private function requested(array $attributes = []): array
    {
        $this->actingAsUser($this->admin);
        $this->postJson($this->orgUrl($this->org, 'branding/app-icon'), ['image' => $this->image(1024, 1024)])->assertOk();
        $app = $this->postJson($this->orgUrl($this->org, 'apps'), $attributes + ['app_name' => 'Rockfest'])->assertCreated()->json('data');

        return $this->postJson($this->orgUrl($this->org, "apps/{$app['id']}/submit"))->assertOk()->json('data');
    }

    private function live(array $app): array
    {
        $this->actingAsUser($this->platformAdmin());
        $this->patchJson("/api/v1/admin/apps/{$app['id']}", ['ios_bundle_id' => 'app.eventos.rockfest', 'android_application_id' => 'app.eventos.rockfest'])->assertOk();
        foreach (['in_progress', 'in_review', 'live'] as $status) {
            $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => $status])->assertOk();
        }

        return $this->getJson("/api/v1/admin/apps/{$app['id']}")->json('data');
    }

    public function test_an_organizer_describes_and_requests_an_app(): void
    {
        $this->actingAsUser($this->admin);
        $event = $this->event($this->org, ['name' => 'Rockfest 2027']);

        $app = $this->postJson($this->orgUrl($this->org, 'apps'), [
            'app_name' => 'Rockfest!', 'store_name' => 'Rockfest – Official', 'event_id' => $event->uuid, 'splash_color' => '#aa0000',
            // Store identifiers and status are not the customer's to set.
            'ios_bundle_id' => 'com.apple.evil', 'status' => 'live',
        ])->assertCreated()
            ->assertJsonPath('data.key', 'rockfest')
            ->assertJsonPath('data.scope', 'event')
            ->assertJsonPath('data.event.name', 'Rockfest 2027')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.ios_bundle_id', null)
            ->assertJsonPath('data.splash_color', '#AA0000')
            ->json('data');

        // A second app with the same name gets its own key.
        $second = $this->postJson($this->orgUrl($this->org, 'apps'), ['app_name' => 'Rockfest'])->assertCreated()->json('data');
        $this->assertNotSame('rockfest', $second['key']);
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9]+$/', $second['key']);

        // No icon yet: cannot be requested.
        $this->postJson($this->orgUrl($this->org, "apps/{$app['id']}/submit"))->assertUnprocessable()->assertJsonPath('code', 'app_icon_missing');
        $this->postJson($this->orgUrl($this->org, "apps/{$app['id']}/icon"), ['image' => $this->image(300, 300)])->assertUnprocessable();
        $this->postJson($this->orgUrl($this->org, "apps/{$app['id']}/icon"), ['image' => $this->image(1024, 1024)])->assertOk()->assertJsonPath('data.has_own_icon', true);

        $this->postJson($this->orgUrl($this->org, "apps/{$app['id']}/submit"))->assertOk()->assertJsonPath('data.status', 'requested');

        // Once requested, the organizer can no longer change or delete it.
        $this->patchJson($this->orgUrl($this->org, "apps/{$app['id']}"), ['app_name' => 'Ander'])->assertConflict()->assertJsonPath('code', 'app_not_editable');
        $this->deleteJson($this->orgUrl($this->org, "apps/{$app['id']}"))->assertConflict();
        $this->deleteJson($this->orgUrl($this->org, "apps/{$second['id']}"))->assertNoContent();
        $this->assertSame(1, AuditLog::query()->where('action', 'white_label.app_requested')->count());
    }

    public function test_an_app_cannot_be_locked_to_an_event_of_another_organization(): void
    {
        $other = $this->organization();
        $foreignEvent = $this->event($other);
        $this->actingAsUser($this->admin);

        $this->postJson($this->orgUrl($this->org, 'apps'), ['app_name' => 'Rockfest', 'event_id' => $foreignEvent->uuid])
            ->assertUnprocessable()->assertJsonPath('code', 'event_not_found');
        $this->assertSame(0, BrandedApp::acrossTenants()->count());
    }

    public function test_branded_apps_need_the_module(): void
    {
        $this->withModules($this->org, ['white_label']);
        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, 'apps'), ['app_name' => 'Rockfest'])
            ->assertForbidden()->assertJsonPath('module', 'branded_app');
        $this->getJson($this->orgUrl($this->org, 'apps'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_release_desk_moves_an_app_to_the_stores(): void
    {
        $app = $this->requested();
        $admin = $this->platformAdmin();
        $this->actingAsUser($admin);

        $this->getJson('/api/v1/admin/apps')->assertOk()->assertJsonPath('data.0.organization.name', 'Rockfest vzw');
        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'live'])->assertConflict()->assertJsonPath('code', 'invalid_status_transition');
        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'in_progress'])->assertOk();
        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'in_review'])->assertUnprocessable()->assertJsonPath('code', 'store_identifiers_missing');
        $this->patchJson("/api/v1/admin/apps/{$app['id']}", ['ios_bundle_id' => 'not a bundle'])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/apps/{$app['id']}", ['ios_bundle_id' => 'app.eventos.rockfest', 'android_application_id' => 'app.eventos.rockfest'])->assertOk();

        $releases = "/api/v1/admin/apps/{$app['id']}/releases";
        $this->postJson($releases, ['platform' => 'ios', 'version' => '1.4.0', 'build_number' => 10, 'track' => 'beta', 'source_commit' => 'abc1234'])->assertCreated()->assertJsonPath('data.status', 'queued');
        $this->postJson($releases, ['platform' => 'ios', 'version' => '1.4.0', 'build_number' => 10, 'track' => 'production'])->assertConflict()->assertJsonPath('code', 'build_number_not_increasing');
        $this->postJson($releases, ['platform' => 'android', 'version' => '1.4.0', 'build_number' => 10, 'track' => 'production'])->assertCreated();
        $release = $this->postJson($releases, ['platform' => 'ios', 'version' => '1.4.1', 'build_number' => 11, 'track' => 'production'])->assertCreated()->json('data');
        $this->patchJson("{$releases}/{$release['id']}", ['status' => 'released'])->assertOk()->assertJsonPath('data.status', 'released');

        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'in_review'])->assertOk();
        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'live'])->assertOk();
        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'suspended'])->assertUnprocessable();

        $manifest = $this->getJson("/api/v1/admin/apps/{$app['id']}/manifest")->assertOk()->json('data');
        $this->assertSame('rockfest', $manifest['key']);
        $this->assertSame(['bundle_id' => 'app.eventos.rockfest', 'next_build_number' => 12], $manifest['ios']);
        $this->assertSame(11, $manifest['android']['next_build_number']);
        $this->assertSame($this->org->uuid, $manifest['lock']['organization']['id']);
        $this->assertNull($manifest['lock']['event']);
        $this->assertNotNull($manifest['icon_url']);
        $this->assertSame('eventos-rockfest', $manifest['deep_link_scheme']);

        // The customer sees the status and releases, but cannot change them.
        $this->actingAsUser($this->admin)->getJson($this->orgUrl($this->org, "apps/{$app['id']}"))->assertOk()
            ->assertJsonPath('data.status', 'live')->assertJsonCount(3, 'data.releases');
        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'suspended', 'reason' => 'x'])->assertNotFound();
        $this->assertSame(1, AuditLog::query()->where('action', 'white_label.app_status_changed')->where('organization_id', $this->org->id)->where('metadata->to', 'live')->count());
    }

    public function test_an_installed_app_gets_its_brand_and_lock_and_a_draft_is_not_served(): void
    {
        $event = $this->event($this->org, ['name' => 'Rockfest 2027'], EventStatus::Published);
        $app = $this->requested(['event_id' => $event->uuid]);
        $this->patchJson($this->orgUrl($this->org, 'branding'), ['primary_color' => '#C81E1E', 'email_reply_to' => 'secret@rockfest.example'])->assertOk();

        // Requested (not yet in production): unknown to the public.
        $this->getJson("/api/v1/public/apps/{$app['key']}/config")->assertNotFound();

        $this->live($app);
        $response = $this->getJson("/api/v1/public/apps/{$app['key']}/config")->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.lock.organization.id', $this->org->uuid)
            ->assertJsonPath('data.lock.event.id', $event->uuid)
            ->assertJsonPath('data.branding.primary_color', '#C81E1E')
            ->assertJsonPath('data.branding.display_name', 'Rockfest');
        $this->assertStringNotContainsString('secret@rockfest.example', $response->getContent());

        $this->postJson("/api/v1/admin/apps/{$app['id']}/status", ['status' => 'suspended', 'reason' => 'Onbetaald'])->assertOk();
        $this->getJson("/api/v1/public/apps/{$app['key']}/config")->assertOk()->assertJsonPath('data.available', false);
        $this->getJson('/api/v1/public/apps/doesnotexist/config')->assertNotFound();
    }

    public function test_the_public_catalogue_can_be_limited_to_one_organization(): void
    {
        $this->event($this->org, ['name' => 'Rockfest 2027'], EventStatus::Published);
        $other = $this->organization();
        $this->event($other, ['name' => 'Jazz 2027'], EventStatus::Published);

        $this->getJson('/api/v1/public/events')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/public/events?organization={$this->org->uuid}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Rockfest 2027');
    }

    public function test_admin_endpoints_are_invisible_to_customers(): void
    {
        $app = $this->requested();
        $this->actingAsUser($this->admin);

        foreach ([['GET', '/api/v1/admin/apps'], ['GET', "/api/v1/admin/apps/{$app['id']}/manifest"], ['PATCH', "/api/v1/admin/apps/{$app['id']}"], ['GET', '/api/v1/admin/domains']] as [$method, $url]) {
            $this->json($method, $url, ['ios_bundle_id' => 'x.y'])->assertNotFound();
        }
    }
}
