<?php

namespace Tests\Feature\Security;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Events\Models\EventUser;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\WhiteLabel\Models\BrandedApp;
use EventOS\Modules\WhiteLabel\Models\Domain;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "A user may never read or modify data of another organization."
 *
 * Two fully populated organizations (A = victim, B = attacker). The attacker is an
 * Organisatiebeheerder of B, i.e. holds every organization permission, and attacks
 * EVERY tenant-scoped route that exists — the route list is discovered at runtime,
 * so a new endpoint is covered automatically.
 */
class TenantIsolationTest extends TestCase
{
    private const PREFIX = 'api/v1/organizations/{organization}';

    /** @var array{org: Organization, admin: User, staff: User, event: Event, membership: Membership, invitation: Invitation, assignment: EventUser} */
    private array $a;

    /** @var array{org: Organization, admin: User, staff: User, event: Event, membership: Membership, invitation: Invitation, assignment: EventUser} */
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->populate('Victim');
        $this->b = $this->populate('Attacker');
    }

    private function populate(string $name): array
    {
        $org = $this->organization(attributes: ['name' => $name]);
        $admin = $this->member($org);
        $staff = $this->member($org, SystemRoles::STAFF);
        $event = $this->event($org, ['name' => "{$name} Fest"]);
        $assignment = $this->assign($event, $staff, SystemRoles::EVENT_STAFF);
        $invitation = $this->tenant()->runAs($org, fn () => Invitation::query()->create([
            'email' => Str::lower($name).'-invitee@example.com',
            'role_id' => Role::findByKey(SystemRoles::STAFF)->id,
            'token_hash' => hash('sha256', Str::random(64)),
            'invited_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
        ]));

        $this->tenant()->runAs($org, fn () => Branding::query()->create(['display_name' => "{$name} Brand", 'primary_color' => '#111111']));
        $domain = $this->tenant()->runAs($org, fn () => Domain::query()->create(['hostname' => Str::lower($name).'.example.org', 'purpose' => 'portal', 'status' => Domain::PENDING, 'verification_token' => 'eventos-verify='.Str::random(40)]));
        $app = $this->tenant()->runAs($org, fn () => BrandedApp::query()->create(['key' => Str::lower($name).'app', 'app_name' => "{$name} App", 'status' => BrandedApp::DRAFT]));

        return [
            'org' => $org, 'admin' => $admin, 'staff' => $staff, 'event' => $event,
            'membership' => $this->membershipOf($org, $staff), 'invitation' => $invitation, 'assignment' => $assignment,
            'domain' => $domain, 'app' => $app,
        ];
    }

    /** @return list<RouteDefinition> */
    private function tenantRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RouteDefinition $r) => str_starts_with($r->uri(), self::PREFIX),
        ));
    }

    /** @param array{org: Organization, event: Event, membership: Membership, invitation: Invitation, assignment: EventUser} $children */
    private function url(RouteDefinition $route, Organization $organization, array $children): string
    {
        return '/'.strtr($route->uri(), [
            '{organization}' => $organization->uuid,
            '{event}' => $children['event']->uuid,
            '{member}' => $children['membership']->uuid,
            '{invitation}' => $children['invitation']->uuid,
            '{eventMember}' => $children['assignment']->uuid,
            '{domain}' => $children['domain']->uuid,
            '{brandedApp}' => $children['app']->uuid,
        ]);
    }

    /** A plausible payload, so a missing tenant check cannot hide behind a validation error. */
    private function payloadFor(RouteDefinition $route): array
    {
        return [
            'name' => 'Overgenomen', 'country' => 'BE', 'display_name' => 'Overgenomen', 'primary_color' => '#FF0000', 'status' => 'published', 'role' => SystemRoles::EVENT_STAFF,
            'email' => 'attacker@example.com', 'user' => $this->b['staff']->uuid,
            'starts_at' => '2027-01-01T00:00:00Z', 'ends_at' => '2027-01-02T00:00:00Z',
            'hostname' => 'overgenomen.example.org', 'purpose' => 'portal', 'app_name' => 'Overgenomen',
        ];
    }

    private function assertVictimUntouched(): void
    {
        $a = $this->a;
        $this->assertSame('Victim', $a['org']->fresh()->name);
        $this->assertSame('Victim Fest', Event::acrossTenants()->find($a['event']->id)?->name);
        $this->assertSame('draft', Event::acrossTenants()->find($a['event']->id)->status->value);
        $this->assertTrue(Membership::acrossTenants()->whereKey($a['membership']->id)->where('role_id', $a['membership']->role_id)->exists());
        $this->assertSame(2, Membership::acrossTenants()->where('organization_id', $a['org']->id)->count());
        $this->assertNull(Invitation::acrossTenants()->find($a['invitation']->id)->revoked_at);
        $this->assertTrue(EventUser::acrossTenants()->whereKey($a['assignment']->id)->exists());
        $this->assertSame(1, Event::acrossTenants()->where('organization_id', $a['org']->id)->count());
        $branding = Branding::acrossTenants()->where('organization_id', $a['org']->id)->sole();
        $this->assertSame(['Victim Brand', '#111111', null], [$branding->display_name, $branding->primary_color, $branding->logo_path]);
        $this->assertSame(['victim.example.org', Domain::PENDING], [Domain::acrossTenants()->find($a['domain']->id)?->hostname, Domain::acrossTenants()->find($a['domain']->id)?->status]);
        $this->assertSame(1, Domain::acrossTenants()->where('organization_id', $a['org']->id)->count());
        $this->assertSame(['Victim App', BrandedApp::DRAFT], [BrandedApp::acrossTenants()->find($a['app']->id)?->app_name, BrandedApp::acrossTenants()->find($a['app']->id)?->status]);
        $this->assertSame(1, BrandedApp::acrossTenants()->where('organization_id', $a['org']->id)->count());
        $this->assertSame(0, AuditLog::query()->where('organization_id', $a['org']->id)->where('actor_user_id', $this->b['admin']->id)->count());
    }

    public function test_every_tenant_route_is_protected_by_the_tenant_middleware(): void
    {
        $routes = $this->tenantRoutes();
        $this->assertGreaterThanOrEqual(20, count($routes));

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('tenant', $middleware, "{$route->uri()} lacks the tenant middleware");
            $this->assertContains('auth:sanctum', $middleware, "{$route->uri()} lacks authentication");
        }

        // Tenant-owned route parameters may only appear below the tenant prefix. Exception: the
        // public catalogue, event selection, offline content and push subscriptions of the visitor app, which take the UUID as a plain
        // string and only ever resolve published events (PublicEventController::findVisible).
        $publicCatalogue = [
            'api/v1/public/events/{event}', 'api/v1/visitor/events/{event}/wallet',
            'api/v1/public/events/{event}/content', 'api/v1/public/push-devices/{pushDevice}/subscriptions/{event}',
        ];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (in_array($route->uri(), $publicCatalogue, true)) {
                continue;
            }
            foreach (['{event}', '{member}', '{invitation}', '{eventMember}', '{domain}', '{brandedApp}'] as $parameter) {
                if (str_contains($route->uri(), $parameter)) {
                    $this->assertStringStartsWith(self::PREFIX, $route->uri());
                }
            }
        }
    }

    public function test_an_admin_of_another_organization_gets_404_on_every_route_of_the_victim(): void
    {
        $this->actingAsUser($this->b['admin']);
        $checked = 0;

        foreach ($this->tenantRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $url = $this->url($route, $this->a['org'], $this->a);
                $response = $this->json($method, $url, $this->payloadFor($route));

                $this->assertSame(404, $response->status(), "{$method} {$route->uri()} returned {$response->status()}");
                $this->assertSame('not_found', $response->json('code'));
                $this->assertStringNotContainsString('Victim', $response->getContent());
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(21, $checked);
        $this->assertVictimUntouched();
    }

    public function test_resources_of_the_victim_cannot_be_reached_through_the_attackers_own_organization(): void
    {
        $this->actingAsUser($this->b['admin']);
        $checked = 0;

        foreach ($this->tenantRoutes() as $route) {
            if (! preg_match('/\{(event|member|invitation|eventMember|domain|brandedApp)\}/', $route->uri())) {
                continue;
            }

            // Attacker's own organization in the path, victim's child resources in the rest of the URL.
            $url = '/'.strtr($route->uri(), [
                '{organization}' => $this->b['org']->uuid,
                '{event}' => $this->a['event']->uuid,
                '{member}' => $this->a['membership']->uuid,
                '{invitation}' => $this->a['invitation']->uuid,
                '{eventMember}' => $this->a['assignment']->uuid,
                '{domain}' => $this->a['domain']->uuid,
                '{brandedApp}' => $this->a['app']->uuid,
            ]);

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $response = $this->json($method, $url, $this->payloadFor($route));
                $this->assertSame(404, $response->status(), "{$method} {$route->uri()} returned {$response->status()}");
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(11, $checked);
        $this->assertVictimUntouched();
    }

    public function test_mixing_own_event_with_victims_assignment_is_refused(): void
    {
        $this->actingAsUser($this->b['admin']);
        $url = $this->orgUrl($this->b['org'], "events/{$this->b['event']->uuid}/members/{$this->a['assignment']->uuid}");

        $this->patchJson($url, ['role' => SystemRoles::EVENT_EVENT_MANAGER])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->assertVictimUntouched();
    }

    public function test_listings_never_contain_data_of_another_organization(): void
    {
        $this->actingAsUser($this->b['admin']);
        $victimIds = [
            $this->a['org']->uuid, $this->a['event']->uuid, $this->a['membership']->uuid,
            $this->a['invitation']->uuid, $this->a['assignment']->uuid, $this->a['admin']->uuid, $this->a['staff']->uuid,
        ];

        foreach (['members', 'events', 'invitations', 'audit-logs', 'roles', 'subscription', 'dashboard', 'branding', '', "events/{$this->b['event']->uuid}/members"] as $path) {
            $body = $this->getJson($this->orgUrl($this->b['org'], $path))->assertOk()->getContent();

            foreach ($victimIds as $id) {
                $this->assertStringNotContainsString($id, $body, "GET /{$path} leaks {$id}");
            }
            $this->assertStringNotContainsString('Victim', $body);
        }

        $this->getJson(self::API.'/me/organizations')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_victims_users_cannot_be_assigned_or_targeted(): void
    {
        $this->actingAsUser($this->b['admin']);

        $this->postJson($this->orgUrl($this->b['org'], "events/{$this->b['event']->uuid}/members"), [
            'user' => $this->a['admin']->uuid, 'role' => SystemRoles::EVENT_EVENT_MANAGER,
        ])->assertStatus(422)->assertJsonValidationErrors('user');

        $this->assertFalse(EventUser::acrossTenants()->where('user_id', $this->a['admin']->id)->where('organization_id', $this->b['org']->id)->exists());
    }

    public function test_tenant_ids_in_payloads_are_ignored(): void
    {
        $this->actingAsUser($this->b['admin']);

        $id = $this->postJson($this->orgUrl($this->b['org'], 'events'), [
            'name' => 'Inbraak', 'starts_at' => '2027-01-01T00:00:00Z', 'ends_at' => '2027-01-02T00:00:00Z',
            'organization_id' => $this->a['org']->id, 'organization' => $this->a['org']->uuid,
        ])->assertCreated()->json('data.id');

        $this->assertSame($this->b['org']->id, Event::acrossTenants()->where('uuid', $id)->sole()->organization_id);

        $this->patchJson($this->orgUrl($this->b['org'], "events/{$id}"), ['organization_id' => $this->a['org']->id])->assertOk();
        $this->assertSame($this->b['org']->id, Event::acrossTenants()->where('uuid', $id)->sole()->organization_id);
        $this->assertVictimUntouched();
    }

    public function test_staff_of_the_victim_organization_cannot_reach_the_attacker_either(): void
    {
        // Symmetry check with the lowest role.
        $this->actingAsUser($this->a['staff']);

        $this->getJson($this->orgUrl($this->b['org']))->assertNotFound();
        $this->getJson($this->orgUrl($this->b['org'], "events/{$this->b['event']->uuid}"))->assertNotFound();
        $this->getJson($this->orgUrl($this->a['org'], "events/{$this->b['event']->uuid}"))->assertNotFound();
    }

    public function test_the_tenant_context_does_not_leak_between_requests(): void
    {
        $this->actingAsUser($this->a['admin'])->getJson($this->orgUrl($this->a['org'], 'events'))
            ->assertOk()->assertJsonPath('data.0.name', 'Victim Fest');
        $this->assertFalse($this->tenant()->has(), 'context must be cleared after the request');

        $this->actingAsUser($this->b['admin'])->getJson($this->orgUrl($this->b['org'], 'events'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Attacker Fest');
        $this->assertFalse($this->tenant()->has());
    }

    public function test_malformed_identifiers_are_rejected_without_hitting_the_database(): void
    {
        $this->actingAsUser($this->b['admin']);

        $this->getJson(self::API.'/organizations/1')->assertNotFound();
        $this->getJson(self::API.'/organizations/'.$this->b['org']->id.'/events')->assertNotFound();
        $this->getJson(self::API."/organizations/{$this->b['org']->uuid}/events/{$this->b['event']->id}")->assertNotFound();
        $this->getJson(self::API."/organizations/{$this->b['org']->uuid}/events/' OR 1=1 --")->assertNotFound();
    }

    public function test_audit_log_of_an_organization_only_contains_its_own_entries(): void
    {
        $this->actingAsUser($this->a['admin'])->patchJson($this->orgUrl($this->a['org']), ['legal_name' => 'Victim BV'])->assertOk();
        $this->actingAsUser($this->b['admin'])->patchJson($this->orgUrl($this->b['org']), ['legal_name' => 'Attacker BV'])->assertOk();

        $entries = $this->getJson($this->orgUrl($this->b['org'], 'audit-logs'))->assertOk()->json('data');

        $this->assertNotEmpty($entries);
        $this->assertSame([$this->b['org']->id], AuditLog::query()->whereIn('uuid', array_column($entries, 'id'))->distinct()->pluck('organization_id')->all());
    }
}
