<?php

namespace Tests\Feature\Security;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Shared\Tenancy\MissingTenantContext;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/** Defense-in-depth below the HTTP layer: global scope, model guards and database constraints. */
class DatabaseIsolationTest extends TestCase
{
    public function test_tenant_scoped_models_refuse_queries_without_a_tenant_context(): void
    {
        $this->expectException(MissingTenantContext::class);

        Event::query()->get();
    }

    public function test_the_global_scope_hides_other_tenants_records(): void
    {
        $a = $this->organization();
        $b = $this->organization();
        $eventA = $this->event($a);
        $eventB = $this->event($b);

        $this->tenant()->runAs($a, function () use ($eventA, $eventB): void {
            $this->assertNotNull(Event::query()->find($eventA->id));
            $this->assertNull(Event::query()->find($eventB->id));
            $this->assertNull(Event::query()->where('uuid', $eventB->uuid)->first());
            $this->assertSame(1, Event::query()->count());
        });
    }

    public function test_records_cannot_be_created_for_another_tenant_inside_a_context(): void
    {
        $a = $this->organization();
        $b = $this->organization();

        $this->expectException(LogicException::class);

        $this->tenant()->runAs($a, function () use ($b): void {
            $event = Event::factory()->make();
            $event->organization_id = $b->id;
            $event->save();
        });
    }

    public function test_organization_id_is_immutable(): void
    {
        $a = $this->organization();
        $b = $this->organization();
        $event = $this->event($a);

        $this->expectException(LogicException::class);

        $this->tenant()->runAs($a, function () use ($event, $b): void {
            $event->organization_id = $b->id;
            $event->save();
        });
    }

    public function test_composite_foreign_keys_block_cross_tenant_event_assignments(): void
    {
        $a = $this->organization();
        $b = $this->organization();
        $userA = $this->member($a, SystemRoles::STAFF);
        $eventB = $this->event($b);
        $role = Role::findByKey(SystemRoles::EVENT_STAFF);

        // Assignment row claims organization A, but points to an event of organization B.
        $this->assertInsertFails(['organization_id' => $a->id, 'event_id' => $eventB->id, 'user_id' => $userA->id, 'role_id' => $role->id]);

        // Assignment row claims organization B, but the user is no member of B.
        $this->assertInsertFails(['organization_id' => $b->id, 'event_id' => $eventB->id, 'user_id' => $userA->id, 'role_id' => $role->id]);

        // Valid once the user is a member of B.
        $this->member($b, SystemRoles::STAFF, $userA);
        DB::table('event_users')->insert(['uuid' => (string) Str::uuid7(), 'organization_id' => $b->id, 'event_id' => $eventB->id, 'user_id' => $userA->id, 'role_id' => $role->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, DB::table('event_users')->count());
    }

    private function assertInsertFails(array $row): void
    {
        try {
            DB::transaction(fn () => DB::table('event_users')->insert($row + ['uuid' => (string) Str::uuid7(), 'created_at' => now(), 'updated_at' => now()]));
            $this->fail('Cross-tenant insert was accepted by the database.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('foreign key constraint fails', $e->getMessage());
        }
    }

    public function test_audit_logs_are_append_only_in_the_database(): void
    {
        $log = app(AuditLogger::class)->record('test.entry', metadata: ['password' => 'geheim', 'nested' => ['token' => 'x', 'ok' => 1]], organization: false);

        $this->assertSame('[redacted]', $log->metadata['password']);
        $this->assertSame('[redacted]', $log->metadata['nested']['token']);
        $this->assertSame(1, $log->metadata['nested']['ok']);

        foreach (['update audit_logs set action = ?' => ['tampered'], 'delete from audit_logs' => []] as $sql => $bindings) {
            try {
                DB::transaction(fn () => DB::statement($sql, $bindings));
                $this->fail("'{$sql}' was accepted.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $this->expectException(LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    public function test_the_tenant_context_cannot_be_rebound_to_another_organization(): void
    {
        $a = $this->organization();
        $b = $this->organization();
        $this->tenant()->set($a);

        try {
            $this->expectException(LogicException::class);
            $this->tenant()->set($b);
        } finally {
            $this->tenant()->clear();
        }
    }

    public function test_the_tenant_context_rejects_a_membership_of_another_organization(): void
    {
        $a = $this->organization();
        $b = $this->organization();
        $user = $this->member($b, SystemRoles::STAFF);
        $membershipInB = Membership::acrossTenants()->where('user_id', $user->id)->sole();

        $this->expectException(LogicException::class);
        $this->tenant()->set($a, $membershipInB);
    }

    public function test_internal_ids_are_never_exposed(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $event = $this->event($organization);
        $this->actingAsUser($admin);

        foreach (['', 'events', "events/{$event->uuid}", 'members'] as $path) {
            $json = $this->getJson($this->orgUrl($organization, $path))->assertOk()->json();
            array_walk_recursive($json, function ($value, $key): void {
                if ($key === 'id') {
                    $this->assertTrue(Str::isUuid((string) $value), "non-UUID id: {$value}");
                }
                $this->assertNotContains($key, ['organization_id', 'user_id', 'role_id', 'event_id', 'password']);
            });
        }
    }

    public function test_privileged_user_attributes_cannot_be_mass_assigned(): void
    {
        // Outside production, Model::shouldBeStrict() turns silent discarding into an exception.
        $this->expectException(MassAssignmentException::class);

        User::query()->create(['name' => 'x', 'email' => 'x@example.com', 'password' => 'een-lang-wachtwoord', 'is_platform_admin' => true]);
    }
}
