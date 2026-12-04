<?php

namespace Tests\Feature\Organizations;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Organization;
use Tests\TestCase;

class OrganizationTest extends TestCase
{
    public function test_a_user_can_create_an_organization_and_becomes_its_admin(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsUser($user)->postJson(self::API.'/organizations', [
            'name' => 'Zomerfestival VZW',
            'country' => 'BE',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Zomerfestival VZW')
            ->assertJsonPath('data.slug', 'zomerfestival-vzw')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.default_currency', 'EUR')
            ->assertJsonMissingPath('data.organization_id');

        $organization = Organization::query()->where('uuid', $response->json('data.id'))->firstOrFail();
        $membership = $this->membershipOf($organization, $user);

        $this->assertSame(SystemRoles::ORGANIZATION_ADMIN, $membership->role->key);
        $this->assertSame(MembershipStatus::Active, $membership->status);
        $this->assertSame($user->id, $organization->created_by_user_id);

        $subscription = Subscription::acrossTenants()->where('organization_id', $organization->id)->with('plan')->sole();
        $this->assertSame('starter', $subscription->plan->key);
        $this->assertSame('trialing', $subscription->status->value);

        $this->assertDatabaseHas(AuditLog::class, ['action' => 'organization.created', 'organization_id' => $organization->id, 'actor_user_id' => $user->id]);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'subscription.changed', 'organization_id' => $organization->id]);
    }

    public function test_slugs_are_unique_and_generated(): void
    {
        $user = User::factory()->create();
        $this->actingAsUser($user);

        $first = $this->postJson(self::API.'/organizations', ['name' => 'Club', 'country' => 'BE'])->assertCreated();
        $second = $this->postJson(self::API.'/organizations', ['name' => 'Club', 'country' => 'BE'])->assertCreated();

        $this->assertSame('club', $first->json('data.slug'));
        $this->assertStringStartsWith('club-', $second->json('data.slug'));

        $this->postJson(self::API.'/organizations', ['name' => 'Ander', 'country' => 'BE', 'slug' => 'club'])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('slug');
    }

    public function test_organization_creation_is_validated(): void
    {
        $this->actingAsUser(User::factory()->create())
            ->postJson(self::API.'/organizations', ['name' => '', 'country' => 'belgium', 'default_currency' => 'eur', 'default_timezone' => 'Mars/Base'])
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonValidationErrors(['name', 'country', 'default_currency', 'default_timezone']);
    }

    public function test_status_cannot_be_set_on_creation(): void
    {
        $response = $this->actingAsUser(User::factory()->create())
            ->postJson(self::API.'/organizations', ['name' => 'Sneaky', 'country' => 'BE', 'status' => 'active'])
            ->assertCreated();

        $this->assertSame('pending', $response->json('data.status'));
    }

    public function test_a_user_can_belong_to_multiple_organizations(): void
    {
        $user = User::factory()->create();
        $a = $this->organization(attributes: ['name' => 'A']);
        $b = $this->organization(attributes: ['name' => 'B']);
        $c = $this->organization(attributes: ['name' => 'C']);
        $this->member($a, SystemRoles::ORGANIZATION_ADMIN, $user);
        $this->member($b, SystemRoles::STAFF, $user);
        $this->member($c, SystemRoles::ORGANIZATION_ADMIN); // someone else

        $response = $this->actingAsUser($user)->getJson(self::API.'/me/organizations')->assertOk();

        $response->assertJsonCount(2, 'data');
        $this->assertEqualsCanonicalizing(['A', 'B'], array_column(array_column($response->json('data'), 'organization'), 'name'));
        $staffEntry = collect($response->json('data'))->firstWhere('organization.name', 'B');
        $this->assertSame('staff', $staffEntry['membership']['role']);
        $this->assertSame([Permissions::ORGANIZATION_VIEW], $staffEntry['membership']['permissions']);

        $this->getJson($this->orgUrl($a))->assertOk()->assertJsonPath('data.name', 'A');
        $this->getJson($this->orgUrl($b))->assertOk()->assertJsonPath('data.name', 'B');
        $this->getJson($this->orgUrl($c))->assertNotFound();
    }

    public function test_admin_can_update_the_organization(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);

        $this->actingAsUser($admin)
            ->patchJson($this->orgUrl($organization), ['name' => 'Nieuwe naam', 'vat_number' => 'BE0123456789', 'default_locale' => 'fr'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nieuwe naam')
            ->assertJsonPath('data.vat_number', 'BE0123456789')
            ->assertJsonPath('data.default_locale', 'fr');

        $log = AuditLog::query()->where('action', 'organization.updated')->sole();
        $this->assertSame($organization->id, $log->organization_id);
        $this->assertSame('Nieuwe naam', $log->metadata['name']['to']);
    }

    public function test_event_manager_and_staff_cannot_update_the_organization(): void
    {
        $organization = $this->organization();

        foreach ([SystemRoles::EVENT_MANAGER, SystemRoles::STAFF] as $role) {
            $user = $this->member($organization, $role);
            $this->actingAsUser($user)->getJson($this->orgUrl($organization))->assertOk();
            $this->patchJson($this->orgUrl($organization), ['name' => 'Hacked'])
                ->assertForbidden()->assertJsonPath('code', 'forbidden');
        }

        $this->assertNotSame('Hacked', $organization->fresh()->name);
    }

    public function test_roles_endpoint_lists_roles_and_permissions(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);

        $response = $this->actingAsUser($admin)->getJson($this->orgUrl($organization, 'roles'))->assertOk();

        $keys = array_column($response->json('data'), 'key');
        $this->assertEqualsCanonicalizing([
            SystemRoles::ORGANIZATION_ADMIN, SystemRoles::EVENT_MANAGER, SystemRoles::STAFF,
            SystemRoles::EVENT_EVENT_MANAGER, SystemRoles::EVENT_STAFF,
        ], $keys);

        $staff = $this->member($organization, SystemRoles::STAFF);
        $this->actingAsUser($staff)->getJson($this->orgUrl($organization, 'roles'))->assertForbidden();
    }

    public function test_subscription_is_visible_to_admins_only(): void
    {
        $user = User::factory()->create();
        $id = $this->actingAsUser($user)->postJson(self::API.'/organizations', ['name' => 'Org', 'country' => 'NL'])->json('data.id');
        $organization = Organization::query()->where('uuid', $id)->firstOrFail();

        $this->getJson($this->orgUrl($organization, 'subscription'))
            ->assertOk()
            ->assertJsonPath('data.plan.key', 'starter')
            ->assertJsonPath('data.status', 'trialing');

        $manager = $this->member($organization, SystemRoles::EVENT_MANAGER);
        $this->actingAsUser($manager)->getJson($this->orgUrl($organization, 'subscription'))->assertForbidden();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $organization = $this->organization();

        $this->getJson($this->orgUrl($organization))->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->postJson(self::API.'/organizations', [])->assertUnauthorized();
        $this->get(self::API.'/me')->assertUnauthorized(); // no Accept header: still JSON, no redirect
    }
}
