<?php

namespace Tests\Feature;

use Database\Seeders\DemoSeeder;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    public function test_demo_command_creates_a_working_demo_organization(): void
    {
        Storage::fake(Branding::LOGO_DISK);

        $this->artisan('eventos:demo')->assertSuccessful();

        $org = Organization::query()->where('slug', DemoSeeder::ORGANIZATION_SLUG)->sole();
        $this->assertSame('active', $org->status->value);

        // The demo organizer logs in and manages their own organization.
        $token = $this->postJson(self::API.'/auth/login', [
            'email' => DemoSeeder::ACCOUNTS['organization_admin'], 'password' => DemoSeeder::PASSWORD,
        ])->assertOk()->json('auth.token');
        $this->withToken($token);

        $this->getJson(self::API.'/me/organizations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.organization.name', 'Zomerklanken vzw');

        $dashboard = $this->getJson($this->orgUrl($org, 'dashboard'))->assertOk();
        $dashboard->assertJsonPath('data.stats.members_active', 4)
            ->assertJsonPath('data.stats.events_total', 3)
            ->assertJsonPath('data.stats.invitations_pending', 1)
            ->assertJsonPath('data.subscription.plan.key', 'pro')
            ->assertJsonPath('data.organization.branding.primary_color', '#E11D48');
        $this->assertNotNull($dashboard->json('data.organization.branding.logo_url'));

        $this->getJson($this->orgUrl($org, 'events'))->assertJsonCount(2, 'data');

        // ...but never the other demo organization.
        $other = Organization::query()->where('slug', 'stadsfeesten-noord')->sole();
        $this->getJson($this->orgUrl($other))->assertNotFound();

        // Running it again changes nothing.
        $this->artisan('eventos:demo')->assertSuccessful();
        $this->assertSame(3, Organization::query()->count());
    }

    public function test_demo_staff_member_only_sees_their_assigned_event(): void
    {
        Storage::fake(Branding::LOGO_DISK);
        $this->artisan('eventos:demo')->assertSuccessful();
        $org = Organization::query()->where('slug', DemoSeeder::ORGANIZATION_SLUG)->sole();

        $token = $this->postJson(self::API.'/auth/login', ['email' => DemoSeeder::ACCOUNTS['staff'], 'password' => DemoSeeder::PASSWORD])->json('auth.token');

        $this->withToken($token)->getJson($this->orgUrl($org, 'events'))->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Zomerklanken Festival 2027');
        $this->getJson($this->orgUrl($org, 'members'))->assertForbidden();

        // At the register: only the terminals of the main bar, with its product grid.
        $festival = $this->getJson($this->orgUrl($org, 'events'))->json('data.0.id');
        $terminals = $this->getJson($this->orgUrl($org, 'events/'.$festival.'/pos/terminals'))->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->assertSame(['Hoofdbar'], array_values(array_unique(array_column(array_column($terminals, 'point_of_sale'), 'name'))));
        $this->getJson($this->orgUrl($org, 'events/'.$festival.'/pos/terminals/'.$terminals[0]['id'].'/catalog'))->assertOk()
            ->assertJsonCount(5, 'data.products')->assertJsonPath('data.products.0.name', 'Pils 25cl')->assertJsonPath('data.products.0.price', 300);
        $this->getJson($this->orgUrl($org, 'events/'.$festival.'/pos/terminals/'.$terminals[0]['id'].'/sales'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', 900)->assertJsonPath('data.0.items.0.quantity', 2);
        $this->getJson($this->orgUrl($org, 'events/'.$festival.'/points-of-sale'))->assertForbidden();
    }

    public function test_demo_command_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('eventos:demo')->assertFailed();
        $this->assertSame(0, Organization::query()->count());
    }
}
