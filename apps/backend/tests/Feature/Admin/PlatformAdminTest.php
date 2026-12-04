<?php

namespace Tests\Feature\Admin;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Tenancy\Notifications\InvitationNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PlatformAdminTest extends TestCase
{
    private function admin(): User
    {
        return User::factory()->platformAdmin()->create();
    }

    public function test_every_admin_route_is_hidden_from_regular_users(): void
    {
        $organization = $this->organization();
        $user = $this->member($organization); // even an organization admin
        $this->actingAsUser($user);

        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/admin'));
        $this->assertGreaterThan(10, $routes->count());

        foreach ($routes as $route) {
            $this->assertContains('platform.admin', $route->gatherMiddleware(), $route->uri());
            $uri = '/'.str_replace(['{organization}', '{user}', '{plan}'], [$organization->uuid, $user->uuid, 'starter'], $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->json($method, $uri)->assertNotFound();
            }
        }
    }

    public function test_admin_ip_allowlist_is_enforced_when_configured(): void
    {
        $admin = $this->admin();
        config(['eventos.admin_ip_allowlist' => '10.0.0.0/8']);

        $this->actingAsUser($admin)->getJson(self::API.'/admin/organizations')->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->getJson(self::API.'/admin/organizations')->assertOk();
    }

    public function test_admin_sees_all_organizations_across_tenants(): void
    {
        $this->organization(attributes: ['name' => 'Alpha']);
        $this->organization(attributes: ['name' => 'Beta']);

        $this->actingAsUser($this->admin())->getJson(self::API.'/admin/organizations')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::API.'/admin/organizations?search=alp')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Alpha');
        $this->getJson(self::API.'/admin/organizations?status=closed')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_platform_admin_has_no_implicit_access_to_the_organizer_boundary(): void
    {
        $organization = $this->organization();

        $this->actingAsUser($this->admin())->getJson($this->orgUrl($organization))->assertNotFound();
        $this->getJson($this->orgUrl($organization, 'events'))->assertNotFound();
    }

    public function test_admin_creates_an_organization_and_invites_its_owner(): void
    {
        Notification::fake();
        $admin = $this->admin();

        $response = $this->actingAsUser($admin)->postJson(self::API.'/admin/organizations', [
            'name' => 'Voetbalclub',
            'country' => 'BE',
            'owner_email' => 'voorzitter@club.example',
        ])->assertCreated();

        $response->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('owner_invitation.email', 'voorzitter@club.example')
            ->assertJsonPath('owner_invitation.role', 'organization_admin');

        $organization = Organization::query()->where('uuid', $response->json('data.id'))->sole();
        $this->assertSame(0, $organization->memberships()->count(), 'the platform admin does not become a member');
        $this->assertSame(1, Invitation::acrossTenants()->where('organization_id', $organization->id)->count());
        Notification::assertSentOnDemand(InvitationNotification::class);
    }

    public function test_plans_and_subscriptions_are_managed_by_the_platform(): void
    {
        $admin = $this->admin();
        $organization = $this->organization();
        $this->actingAsUser($admin);

        $this->postJson(self::API.'/admin/plans', ['key' => 'festival_xl', 'name' => 'Festival XL', 'price_monthly' => 49900, 'limits' => ['max_events' => 100], 'is_default' => true])
            ->assertCreated()->assertJsonPath('data.price_monthly.amount', 49900)->assertJsonPath('data.is_default', true);
        $this->getJson(self::API.'/admin/plans')->assertOk()->assertJsonCount(4, 'data');
        $this->assertSame(1, Plan::query()->where('is_default', true)->count());

        $this->patchJson(self::API.'/admin/plans/festival_xl', ['price_monthly' => 39900])->assertOk()->assertJsonPath('data.price_monthly.amount', 39900);

        $url = self::API."/admin/organizations/{$organization->uuid}/subscriptions";
        $this->postJson($url, ['plan' => 'pro'])->assertCreated()->assertJsonPath('data.plan.key', 'pro')->assertJsonPath('data.status', 'active');
        $this->postJson($url, ['plan' => 'festival_xl', 'status' => 'active'])->assertCreated();
        $this->postJson($url, ['plan' => 'does_not_exist'])->assertStatus(422);

        $history = $this->getJson($url)->assertOk()->json('data');
        $this->assertCount(2, $history);
        $this->assertSame('festival_xl', $history[0]['plan']['key']);
        $this->assertNull($history[0]['ended_at']);
        $this->assertNotNull($history[1]['ended_at']);
        $this->assertSame(1, Subscription::acrossTenants()->where('organization_id', $organization->id)->whereNull('ended_at')->count());
    }

    public function test_only_one_current_subscription_is_allowed_by_the_database(): void
    {
        $organization = $this->organization();
        $plan = Plan::query()->where('key', 'pro')->sole();
        $row = ['organization_id' => $organization->id, 'plan_id' => $plan->id, 'status' => 'active', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()];

        \DB::table('subscriptions')->insert($row + ['uuid' => (string) \Str::uuid7()]);
        $this->expectException(UniqueConstraintViolationException::class);
        \DB::table('subscriptions')->insert($row + ['uuid' => (string) \Str::uuid7()]);
    }

    public function test_admin_can_disable_a_user_which_revokes_all_tokens(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();
        $user->createToken('a');

        $this->actingAsUser($admin)->postJson(self::API."/admin/users/{$user->uuid}/status", ['status' => 'disabled'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson(self::API."/admin/users/{$user->uuid}/status", ['status' => 'disabled', 'reason' => 'Misbruik'])
            ->assertOk()->assertJsonPath('data.status', 'disabled');

        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'user.status_changed', 'subject_uuid' => $user->uuid, 'actor_user_id' => $admin->id]);

        $this->postJson(self::API."/admin/users/{$admin->uuid}/status", ['status' => 'disabled', 'reason' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'cannot_change_own_status');
    }

    public function test_admin_audit_log_is_cross_tenant_and_filterable(): void
    {
        $admin = $this->admin();
        $a = $this->organization();
        $b = $this->organization();
        foreach ([$a, $b] as $org) {
            $this->actingAsUser($this->member($org))->patchJson($this->orgUrl($org), ['name' => 'Gewijzigd '.$org->id])->assertOk();
        }

        $this->actingAsUser($admin)->getJson(self::API.'/admin/audit-logs?action=organization.updated')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::API."/admin/audit-logs?action=organization.updated&organization={$a->uuid}")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_platform_admin_can_only_be_granted_from_the_console(): void
    {
        $user = User::factory()->create(['email' => 'ops@eventos.example']);

        $this->artisan('eventos:platform-admin', ['email' => 'ops@eventos.example'])->assertSuccessful();
        $this->assertTrue($user->fresh()->is_platform_admin);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'platform_admin.granted', 'subject_uuid' => $user->uuid]);

        $this->artisan('eventos:platform-admin', ['email' => 'ops@eventos.example', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->fresh()->is_platform_admin);
        $this->artisan('eventos:platform-admin', ['email' => 'nobody@eventos.example'])->assertFailed();
    }
}
