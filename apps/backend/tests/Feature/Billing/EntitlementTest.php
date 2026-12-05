<?php

namespace Tests\Feature\Billing;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use Tests\TestCase;

/** Modules and limits of a plan: enforced on management actions, never on running operations. */
class EntitlementTest extends TestCase
{
    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->organization();
        $this->admin = $this->member($this->org);
    }

    private function plan(array $attributes = []): Plan
    {
        return Plan::query()->create($attributes + [
            'key' => 'test_'.uniqid(), 'name' => 'Test', 'price_monthly' => 1000, 'currency' => 'EUR',
            'trial_days' => 0, 'limits' => [], 'modules' => [], 'is_active' => true,
        ]);
    }

    private function subscribe(Plan $plan, ?SubscriptionStatus $status = null, ?Organization $org = null): void
    {
        app(ChangeSubscription::class)->handle($org ?? $this->org, $plan, $status);
    }

    private function platformAdmin(): User
    {
        return User::factory()->platformAdmin()->create();
    }

    public function test_a_customer_without_subscription_is_not_bound_by_a_plan(): void
    {
        $this->actingAsUser($this->admin)->getJson($this->orgUrl($this->org, 'entitlements'))
            ->assertOk()
            ->assertJsonPath('data.plan', null)
            ->assertJsonPath('data.modules.0.enabled', true)
            ->assertJsonPath('data.modules.0.source', 'no_plan')
            ->assertJsonPath('data.limits.0.limit', null);
    }

    public function test_a_module_outside_the_plan_blocks_changes_but_not_reading(): void
    {
        $this->subscribe($this->plan(['modules' => ['cashless']]));
        $event = $this->event($this->org);
        $url = $this->orgUrl($this->org, "events/{$event->uuid}/product-categories");

        $this->actingAsUser($this->admin)->postJson($url, ['name' => 'Dranken'])
            ->assertForbidden()->assertJsonPath('code', 'module_not_in_plan')->assertJsonPath('module', 'pos');
        $this->getJson($url)->assertOk();

        $this->postJson($this->orgUrl($this->org, "events/{$event->uuid}/stages"), ['name' => 'Main'])
            ->assertForbidden()->assertJsonPath('module', 'experience');
    }

    public function test_a_platform_admin_override_switches_a_module_on_for_one_customer(): void
    {
        $this->subscribe($this->plan(['modules' => []]));
        $event = $this->event($this->org);
        $other = $this->organization();
        $otherAdmin = $this->member($other);
        $this->subscribe($this->plan(['modules' => []]), null, $other);
        $otherEvent = $this->event($other);

        $this->actingAsUser($this->platformAdmin())
            ->putJson(self::API."/admin/organizations/{$this->org->uuid}/modules/pos", ['mode' => 'on'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->putJson(self::API."/admin/organizations/{$this->org->uuid}/modules/pos", ['mode' => 'on', 'reason' => 'Pilot zomer 2027'])
            ->assertOk()->assertJsonPath('data.modules.0.key', 'pos')->assertJsonPath('data.modules.0.enabled', true)->assertJsonPath('data.modules.0.source', 'override');
        $this->putJson(self::API."/admin/organizations/{$this->org->uuid}/modules/unknown", ['mode' => 'on', 'reason' => 'x'])->assertNotFound();

        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, "events/{$event->uuid}/product-categories"), ['name' => 'Dranken'])->assertCreated();
        // Only this customer.
        $this->actingAsUser($otherAdmin)->postJson($this->orgUrl($other, "events/{$otherEvent->uuid}/product-categories"), ['name' => 'Dranken'])->assertForbidden();

        $log = AuditLog::query()->where('action', 'customer.module_override')->sole();
        $this->assertSame($this->org->id, $log->organization_id);
        $this->assertSame(['module' => 'pos', 'from' => 'plan', 'to' => 'on', 'reason' => 'Pilot zomer 2027'], $log->metadata);

        // Back to the plan.
        $this->actingAsUser($this->platformAdmin())->putJson(self::API."/admin/organizations/{$this->org->uuid}/modules/pos", ['mode' => 'plan'])
            ->assertOk()->assertJsonPath('data.modules.0.enabled', false)->assertJsonPath('data.modules.0.source', 'plan');
    }

    public function test_a_cancelled_subscription_keeps_no_module(): void
    {
        $this->subscribe($this->plan(['modules' => ['pos']]));
        $event = $this->event($this->org);

        $this->actingAsUser($this->platformAdmin())->postJson(self::API."/admin/organizations/{$this->org->uuid}/subscription/status", ['status' => 'cancelled', 'reason' => 'Opgezegd per mail'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, "events/{$event->uuid}/product-categories"), ['name' => 'Dranken'])
            ->assertForbidden()->assertJsonPath('code', 'module_not_in_plan');
        $this->getJson($this->orgUrl($this->org, 'entitlements'))->assertJsonPath('data.modules.0.source', 'cancelled');
    }

    public function test_the_event_limit_counts_only_events_that_are_not_archived_or_cancelled(): void
    {
        $this->subscribe($this->plan(['limits' => ['max_events' => 1]]));
        $existing = $this->event($this->org);
        $payload = ['name' => 'Tweede', 'starts_at' => '2027-07-01T10:00:00Z', 'ends_at' => '2027-07-02T10:00:00Z'];

        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, 'events'), $payload)
            ->assertForbidden()->assertJsonPath('code', 'plan_limit_reached')->assertJsonPath('limit', 'max_events')->assertJsonPath('max', 1)->assertJsonPath('used', 1);

        $this->postJson($this->orgUrl($this->org, "events/{$existing->uuid}/status"), ['status' => 'archived'])->assertOk();
        $this->postJson($this->orgUrl($this->org, 'events'), $payload)->assertCreated();
    }

    public function test_an_open_invitation_reserves_a_seat(): void
    {
        $this->subscribe($this->plan(['limits' => ['max_members' => 2]]));

        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, 'invitations'), ['email' => 'a@example.com', 'role' => SystemRoles::STAFF])->assertCreated();
        $this->postJson($this->orgUrl($this->org, 'invitations'), ['email' => 'b@example.com', 'role' => SystemRoles::STAFF])
            ->assertForbidden()->assertJsonPath('code', 'plan_limit_reached')->assertJsonPath('limit', 'max_members');
        // Re-inviting the same address replaces the open invitation: no extra seat.
        $this->postJson($this->orgUrl($this->org, 'invitations'), ['email' => 'a@example.com', 'role' => SystemRoles::STAFF])->assertCreated();

        $this->getJson($this->orgUrl($this->org, 'entitlements'))
            ->assertJsonPath('data.limits.0.key', 'max_members')->assertJsonPath('data.limits.0.used', 2)->assertJsonPath('data.limits.0.limit', 2);
    }

    public function test_the_terminal_limit_covers_new_terminals_points_of_sale_and_reactivation(): void
    {
        $this->subscribe($this->plan(['modules' => ['pos'], 'limits' => ['max_terminals' => 2]]));
        $event = $this->event($this->org);
        $base = $this->orgUrl($this->org, "events/{$event->uuid}");

        $this->actingAsUser($this->admin)->postJson("{$base}/points-of-sale", ['name' => 'Bar', 'type' => 'bar', 'terminals' => 3])
            ->assertForbidden()->assertJsonPath('code', 'plan_limit_reached');
        $pos = $this->postJson("{$base}/points-of-sale", ['name' => 'Bar', 'type' => 'bar', 'terminals' => 2])->assertCreated()->json('data');
        $this->postJson("{$base}/points-of-sale/{$pos['id']}/terminals", ['name' => 'Extra'])->assertForbidden();

        // Disabling is always possible; it frees a seat.
        $first = $pos['terminals'][0]['id'];
        $this->patchJson("{$base}/terminals/{$first}", ['status' => 'disabled'])->assertOk();
        $this->postJson("{$base}/points-of-sale/{$pos['id']}/terminals", ['name' => 'Extra'])->assertCreated();
        $this->patchJson("{$base}/terminals/{$first}", ['status' => 'active'])->assertForbidden()->assertJsonPath('code', 'plan_limit_reached');
    }

    public function test_a_limit_override_and_unlimited(): void
    {
        $this->subscribe($this->plan(['limits' => ['max_events' => 0]]));
        $payload = ['name' => 'Fest', 'starts_at' => '2027-07-01T10:00:00Z', 'ends_at' => '2027-07-02T10:00:00Z'];
        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, 'events'), $payload)->assertForbidden();

        $this->actingAsUser($this->platformAdmin())->putJson(self::API."/admin/organizations/{$this->org->uuid}/limits/max_events", ['mode' => 'custom', 'value' => 1, 'reason' => 'Extra event'])
            ->assertOk()->assertJsonPath('data.limits.1.limit', 1)->assertJsonPath('data.limits.1.source', 'override');
        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, 'events'), $payload)->assertCreated();
        $this->postJson($this->orgUrl($this->org, 'events'), $payload)->assertForbidden();

        $this->actingAsUser($this->platformAdmin())->putJson(self::API."/admin/organizations/{$this->org->uuid}/limits/max_events", ['mode' => 'unlimited', 'reason' => 'Enterprise-deal'])
            ->assertOk()->assertJsonPath('data.limits.1.limit', null);
        $this->actingAsUser($this->admin)->postJson($this->orgUrl($this->org, 'events'), $payload)->assertCreated();
        $this->assertSame(2, AuditLog::query()->where('action', 'customer.limit_override')->count());
    }

    public function test_push_needs_the_push_module_but_the_program_change_is_kept(): void
    {
        $this->subscribe($this->plan(['modules' => ['experience']]));
        $event = $this->event($this->org, [], EventStatus::Published);
        $base = $this->orgUrl($this->org, "events/{$event->uuid}");

        $this->actingAsUser($this->admin)->postJson("{$base}/push", ['title' => ['nl' => 'Hallo'], 'body' => ['nl' => 'Test']])
            ->assertForbidden()->assertJsonPath('module', 'push');
        $this->postJson("{$base}/news", ['title' => ['nl' => 'Nieuws'], 'body' => ['nl' => 'Tekst'], 'publish' => 'now', 'push' => true])
            ->assertForbidden()->assertJsonPath('module', 'push');
        $this->postJson("{$base}/news", ['title' => ['nl' => 'Nieuws'], 'body' => ['nl' => 'Tekst'], 'publish' => 'now'])->assertCreated();
    }

    public function test_running_operations_are_never_blocked_by_the_plan(): void
    {
        $this->subscribe($this->plan(['modules' => []]));
        $event = $this->event($this->org);
        $base = $this->orgUrl($this->org, "events/{$event->uuid}");
        $this->actingAsUser($this->admin);

        // Reading sales history, wallets, offline status: always.
        $this->getJson("{$base}/sales")->assertOk();
        $this->getJson("{$base}/wallets")->assertOk();
        $this->getJson("{$base}/edge/status")->assertOk();
        $this->getJson("{$base}/refunds")->assertOk();
    }

    public function test_the_organizer_sees_usage_and_the_plans_on_offer(): void
    {
        $this->subscribe(Plan::query()->where('key', 'pro')->firstOrFail());
        $staff = $this->member($this->org, SystemRoles::STAFF);

        $this->actingAsUser($this->admin)->getJson($this->orgUrl($this->org, 'usage?days=14'))
            ->assertOk()->assertJsonCount(14, 'data.series')->assertJsonPath('data.days', 14);
        $plans = $this->getJson($this->orgUrl($this->org, 'plans'))->assertOk()->json('data');
        $this->assertSame(['starter', 'pro', 'enterprise'], array_column($plans, 'key'));
        $this->assertSame(['pos', 'cashless', 'offline', 'experience', 'push', 'white_label'], $plans[1]['modules']);

        // Staff sees which modules are on (the portal needs it), but not usage or prices.
        $this->actingAsUser($staff)->getJson($this->orgUrl($this->org, 'entitlements'))->assertOk()->assertJsonPath('data.plan.key', 'pro');
        $this->getJson($this->orgUrl($this->org, 'usage'))->assertForbidden();
        $this->getJson($this->orgUrl($this->org, 'plans'))->assertForbidden();
    }

    public function test_plans_accept_only_known_modules_and_limits(): void
    {
        $this->actingAsUser($this->platformAdmin());
        $this->postJson(self::API.'/admin/plans', ['key' => 'x', 'name' => 'X', 'price_monthly' => 0, 'modules' => ['pos', 'teleport']])
            ->assertUnprocessable()->assertJsonValidationErrors('modules.1');
        $this->postJson(self::API.'/admin/plans', ['key' => 'x', 'name' => 'X', 'price_monthly' => 0, 'limits' => ['max_unicorns' => 3]])
            ->assertUnprocessable()->assertJsonValidationErrors('limits');
        $this->postJson(self::API.'/admin/plans', ['key' => 'x', 'name' => 'X', 'price_monthly' => 0, 'modules' => ['push', 'pos'], 'limits' => ['max_terminals' => 4, 'max_events' => null], 'transaction_fee_bps' => 125])
            ->assertCreated()
            ->assertJsonPath('data.modules', ['pos', 'push'])
            ->assertJsonPath('data.limits', ['max_terminals' => 4])
            ->assertJsonPath('data.transaction_fee_bps', 125);
        $this->getJson(self::API.'/admin/plans')->assertOk()->assertJsonPath('meta.modules.pos.name', 'Kassa (POS)');
    }

    /** Admin routes are hidden (404) from everyone but Platform Admins, even organization admins. */
    public function test_a_regular_user_cannot_manage_entitlements(): void
    {
        $this->actingAsUser($this->admin);
        $this->putJson(self::API."/admin/organizations/{$this->org->uuid}/modules/pos", ['mode' => 'on', 'reason' => 'zelf'])->assertNotFound();
        $this->putJson(self::API."/admin/organizations/{$this->org->uuid}/limits/max_events", ['mode' => 'unlimited', 'reason' => 'zelf'])->assertNotFound();
        $this->postJson(self::API."/admin/organizations/{$this->org->uuid}/subscription/status", ['status' => 'active', 'reason' => 'zelf'])->assertNotFound();
        $this->getJson(self::API.'/admin/customers')->assertNotFound();
    }
}
