<?php

namespace Tests\Feature\Organizations;

use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    public function test_admin_dashboard_contains_stats_upcoming_events_subscription_and_activity(): void
    {
        $org = $this->organization();
        $admin = $this->member($org);
        $this->member($org, SystemRoles::STAFF);
        app(ChangeSubscription::class)->handle($org, Plan::query()->where('key', 'starter')->sole());

        $soon = $this->event($org, ['name' => 'Binnenkort', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(4)], EventStatus::Published);
        $this->event($org, ['name' => 'Later', 'starts_at' => now()->addMonths(2), 'ends_at' => now()->addMonths(2)->addDay()]);
        $this->event($org, ['name' => 'Voorbij', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subMonth()->addDay()], EventStatus::Archived);

        $response = $this->actingAsUser($admin)->getJson($this->orgUrl($org, 'dashboard'))->assertOk();

        $response->assertJsonPath('data.organization.id', $org->uuid)
            ->assertJsonPath('data.membership.role', SystemRoles::ORGANIZATION_ADMIN)
            ->assertJsonPath('data.stats.events_total', 3)
            ->assertJsonPath('data.stats.events_by_status.archived', 1)
            ->assertJsonPath('data.stats.events_by_status.published', 1)
            ->assertJsonPath('data.stats.events_upcoming', 2)
            ->assertJsonPath('data.stats.members_active', 2)
            ->assertJsonPath('data.stats.invitations_pending', 0)
            ->assertJsonPath('data.upcoming_events.0.id', $soon->uuid)
            ->assertJsonCount(2, 'data.upcoming_events')
            ->assertJsonPath('data.subscription.plan.key', 'starter');

        $this->assertIsArray($response->json('data.recent_activity'));
    }

    public function test_staff_only_sees_their_own_events_and_no_admin_blocks(): void
    {
        $org = $this->organization();
        $staff = $this->member($org, SystemRoles::STAFF);
        $mine = $this->event($org, ['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
        $this->event($org, ['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
        $this->assign($mine, $staff);

        $this->actingAsUser($staff)->getJson($this->orgUrl($org, 'dashboard'))
            ->assertOk()
            ->assertJsonPath('data.stats.events_total', 1)
            ->assertJsonPath('data.upcoming_events.0.id', $mine->uuid)
            ->assertJsonPath('data.stats.members_active', null)
            ->assertJsonPath('data.stats.invitations_pending', null)
            ->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.recent_activity', null);
    }
}
