<?php

namespace Tests\Feature\Admin;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use Tests\TestCase;

class AdminPortalTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->platformAdmin()->create();
    }

    public function test_platform_statistics_aggregate_all_tenants(): void
    {
        $a = $this->organization();
        $b = $this->organization(OrganizationStatus::Suspended);
        $this->member($a);
        $this->member($b);
        $this->event($a, ['starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addDay()], EventStatus::Published);
        $this->event($b, [], EventStatus::Live);
        app(ChangeSubscription::class)->handle($a, Plan::query()->where('key', 'pro')->sole(), SubscriptionStatus::Active);
        app(ChangeSubscription::class)->handle($b, Plan::query()->where('key', 'starter')->sole());

        $response = $this->actingAsUser($this->admin)->getJson(self::API.'/admin/stats')->assertOk();

        $response->assertJsonPath('data.organizations.total', 2)
            ->assertJsonPath('data.organizations.by_status.suspended', 1)
            ->assertJsonPath('data.users.total', 3)
            ->assertJsonPath('data.users.platform_admins', 1)
            ->assertJsonPath('data.events.total', 2)
            ->assertJsonPath('data.events.by_status.live', 1)
            ->assertJsonPath('data.events.upcoming', 1)
            ->assertJsonPath('data.subscriptions.mrr.amount', 14900)
            ->assertJsonCount(12, 'data.growth');

        $this->assertSame(2, collect($response->json('data.subscriptions.by_plan'))->sum('count'));
        $this->assertSame(2, collect($response->json('data.growth'))->sum('organizations'));
    }

    public function test_admin_lists_events_and_subscriptions_across_organizations(): void
    {
        $a = $this->organization(attributes: ['name' => 'Alfa']);
        $b = $this->organization(attributes: ['name' => 'Beta']);
        $this->event($a, ['name' => 'Alfa Fest']);
        $this->event($b, ['name' => 'Beta Fest'], EventStatus::Published);
        app(ChangeSubscription::class)->handle($a, Plan::query()->where('key', 'starter')->sole());
        app(ChangeSubscription::class)->handle($b, Plan::query()->where('key', 'pro')->sole());

        $this->actingAsUser($this->admin);

        $this->getJson(self::API.'/admin/events')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::API.'/admin/events?status=published')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.organization.name', 'Beta');
        $this->getJson(self::API."/admin/events?organization={$a->uuid}")->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Alfa Fest');

        $this->getJson(self::API.'/admin/subscriptions')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::API.'/admin/subscriptions?plan=pro')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.organization.name', 'Beta');
    }

    public function test_organization_detail_shows_administrators_usage_and_plan(): void
    {
        $org = $this->organization();
        $owner = $this->member($org, user: User::factory()->create(['email' => 'eigenaar@example.com']));
        $this->member($org, SystemRoles::STAFF);
        $this->event($org);
        app(ChangeSubscription::class)->handle($org, Plan::query()->where('key', 'starter')->sole());

        $this->actingAsUser($this->admin)->getJson(self::API."/admin/organizations/{$org->uuid}")
            ->assertOk()
            ->assertJsonPath('data.id', $org->uuid)
            ->assertJsonPath('data.counts.members', 2)
            ->assertJsonPath('data.counts.events', 1)
            ->assertJsonCount(1, 'data.administrators')
            ->assertJsonPath('data.administrators.0.email', $owner->email)
            ->assertJsonPath('data.subscription.plan.key', 'starter')
            ->assertJsonPath('data.branding.primary_color', '#4F46E5');

        $this->getJson(self::API.'/admin/organizations')->assertJsonPath('data.0.members_count', 2);
    }

    public function test_user_detail_lists_memberships_of_all_organizations(): void
    {
        $user = User::factory()->create();
        $this->member($this->organization(attributes: ['name' => 'Een']), SystemRoles::STAFF, $user);
        $this->member($this->organization(attributes: ['name' => 'Twee']), SystemRoles::ORGANIZATION_ADMIN, $user);

        $this->actingAsUser($this->admin)->getJson(self::API."/admin/users/{$user->uuid}")
            ->assertOk()
            ->assertJsonCount(2, 'data.memberships')
            ->assertJsonPath('data.memberships.1.organization.name', 'Twee')
            ->assertJsonPath('data.memberships.1.role', SystemRoles::ORGANIZATION_ADMIN);

        $this->getJson(self::API.'/admin/users?platform_admin=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->admin->uuid);
    }

    public function test_settings_are_validated_audited_and_public_values_exposed(): void
    {
        $this->getJson(self::API.'/platform')->assertOk()->assertJsonPath('data.platform_name', 'EventOS')
            ->assertJsonPath('data.allow_registration', true);

        $this->actingAsUser($this->admin)->patchJson(self::API.'/admin/settings', ['allow_registration' => 'nee'])
            ->assertJsonValidationErrors('allow_registration');
        $this->patchJson(self::API.'/admin/settings', ['support_email' => 'geen-mail'])->assertJsonValidationErrors('support_email');

        $this->patchJson(self::API.'/admin/settings', [
            'platform_name' => 'EventOS Demo', 'announcement' => 'Onderhoud zondag 02:00', 'allow_registration' => false,
        ])->assertOk()->assertJsonPath('data.platform_name', 'EventOS Demo')->assertJsonPath('data.allow_registration', false);

        $this->getJson(self::API.'/platform')->assertJsonPath('data.announcement', 'Onderhoud zondag 02:00');

        $log = AuditLog::query()->where('action', 'platform.settings_updated')->sole();
        $this->assertSame(['from' => true, 'to' => false], $log->metadata['allow_registration']);
        $this->assertNull($log->organization_id);
    }

    public function test_closing_registration_blocks_self_signup_but_not_invitations(): void
    {
        $this->actingAsUser($this->admin)->patchJson(self::API.'/admin/settings', ['allow_registration' => false])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson(self::API.'/auth/register', [
            'name' => 'Nieuw', 'email' => 'nieuw@example.com', 'password' => 'een-lang-wachtwoord', 'password_confirmation' => 'een-lang-wachtwoord',
        ])->assertForbidden()->assertJsonPath('code', 'registration_disabled');

        $this->assertDatabaseMissing('users', ['email' => 'nieuw@example.com']);
    }

    public function test_closing_self_service_organizations_blocks_creation_but_not_the_platform(): void
    {
        $this->actingAsUser($this->admin)->patchJson(self::API.'/admin/settings', ['allow_organization_creation' => false])->assertOk();

        $this->actingAsUser(User::factory()->create())->postJson(self::API.'/organizations', ['name' => 'Eigen club', 'country' => 'BE'])
            ->assertForbidden()->assertJsonPath('code', 'organization_creation_disabled');

        $this->actingAsUser($this->admin)->postJson(self::API.'/admin/organizations', [
            'name' => 'Via platform', 'country' => 'BE', 'owner_email' => 'baas@example.com',
        ])->assertCreated();
    }
}
