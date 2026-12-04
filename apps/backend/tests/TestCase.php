<?php

namespace Tests;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Events\Models\EventUser;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Seeds system roles, permissions and plans once per test run. */
    protected bool $seed = true;

    protected const API = '/api/v1';

    protected function tenant(): TenantContext
    {
        return app(TenantContext::class);
    }

    protected function organization(OrganizationStatus $status = OrganizationStatus::Active, array $attributes = []): Organization
    {
        return Organization::factory()->status($status)->create($attributes);
    }

    protected function member(Organization $organization, string $role = SystemRoles::ORGANIZATION_ADMIN, ?User $user = null, MembershipStatus $status = MembershipStatus::Active): User
    {
        $user ??= User::factory()->create();

        $this->tenant()->runAs($organization, fn () => Membership::query()->create([
            'user_id' => $user->id,
            'role_id' => Role::findByKey($role)->id,
            'status' => $status,
            'joined_at' => now(),
        ]));

        return $user;
    }

    protected function membershipOf(Organization $organization, User $user): Membership
    {
        return Membership::acrossTenants()->where('organization_id', $organization->id)->where('user_id', $user->id)->firstOrFail();
    }

    /** @param array<string, mixed> $attributes */
    protected function event(Organization $organization, array $attributes = [], ?EventStatus $status = null): Event
    {
        return $this->tenant()->runAs($organization, function () use ($attributes, $status): Event {
            $factory = Event::factory();

            return ($status ? $factory->status($status) : $factory)->create($attributes);
        });
    }

    protected function assign(Event $event, User $user, string $role = SystemRoles::EVENT_STAFF): EventUser
    {
        $organization = Organization::query()->findOrFail($event->organization_id);

        return $this->tenant()->runAs($organization, fn () => EventUser::query()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'role_id' => Role::findByKey($role)->id,
        ]));
    }

    protected function actingAsUser(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    protected function orgUrl(Organization $organization, string $path = ''): string
    {
        return self::API.'/organizations/'.$organization->uuid.($path !== '' ? '/'.ltrim($path, '/') : '');
    }
}
