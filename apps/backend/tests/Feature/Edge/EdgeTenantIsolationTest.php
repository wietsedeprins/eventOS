<?php

namespace Tests\Feature\Edge;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Wallet\Models\WalletReservation;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithEdge;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/**
 * Sprint 1 rule: a user (here also: a local server) may never read or change data of another
 * organization. Every edge boundary is tested explicitly.
 */
class EdgeTenantIsolationTest extends TestCase
{
    use InteractsWithEdge, InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
        $this->topUpOnline(10000);
        $this->createQr();
    }

    public function test_a_local_server_only_sees_and_touches_its_own_organization_and_event(): void
    {
        // Organization A: server + device + allocation.
        $a = $this->enrollServer();
        $this->enrollDevice();
        $grantA = $this->allocate()[0];

        // Organization B with its own event and server.
        $orgB = $this->organization();
        $eventB = $this->event($orgB, ['currency' => 'EUR'], EventStatus::Live);
        $adminB = $this->member($orgB);
        $codeB = $this->asUser($adminB, 'POST', $this->eventUrl('edge/servers', $eventB), ['name' => 'LS-B'])->assertCreated()->json('data.enrollment_code');
        $b = $this->postJson(self::API.'/edge/enroll', ['code' => $codeB, 'csr' => self::csr(self::p256()), 'hostnames' => ['10.1.0.2']])->assertCreated()->json('data');

        // B cannot release, see or reconcile A's allocation.
        $this->edge('POST', 'allocations/'.$grantA['allocation'].'/release', ['consumed_amount' => 0, 'transaction_count' => 0], $b['token'])->assertNotFound();
        $this->assertSame([], $this->edge('GET', 'allocations', [], $b['token'])->assertOk()->json('data'));
        $this->assertSame([], $this->edge('GET', 'reconciliation', [], $b['token'])->assertOk()->json('data.allocations'));
        $this->assertSame([], $this->edge('POST', 'allocations', ['idempotency_key' => 'b-allocation-1'], $b['token'])->assertOk()->json('data.allocations'), 'no wallets of A');
        $this->assertSame([], json_decode($this->edge('GET', 'config', [], $b['token'])->json('data.data'), true)['devices']);

        // B cannot enroll a device registered for A's event.
        $code = $this->asUser($this->member($this->org), 'POST', $this->eventUrl('edge/devices'), ['terminal' => $this->terminal()->uuid, 'name' => 'Kassa A'])->json('data.enrollment_code');
        $this->edge('POST', 'devices/enroll', ['code' => $code, 'csr' => self::csr(self::p256())], $b['token'])->assertUnprocessable()->assertJsonPath('code', 'invalid_enrollment_code');

        // Records of A replayed by B are rejected and nothing is booked.
        $record = $this->record($grantA['allocation'], [['product' => $this->product(300), 'qty' => 1]]);
        $this->edge('POST', 'sync/batches', ['batch_uuid' => (string) Str::uuid7(), 'records' => [$record]], $b['token'])->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')->assertJsonPath('data.results.0.code', 'binding_mismatch');
        $this->assertSame(0, WalletReservation::acrossTenants()->where('uuid', $grantA['allocation'])->value('consumed_amount'));

        // A's own sync still works.
        $this->sync([$record], null)->assertOk()->assertJsonPath('data.results.0.status', 'accepted');
        unset($a);
    }

    public function test_organizers_cannot_manage_another_organizations_event_network(): void
    {
        $this->enrollServer();
        $this->enrollDevice();
        $grant = $this->allocate()[0];

        $orgB = $this->organization();
        $intruder = $this->member($orgB);
        foreach (['edge/servers', 'edge/devices', 'edge/policy', 'edge/status', 'edge/transactions'] as $path) {
            $this->asUser($intruder, 'GET', $this->eventUrl($path))->assertNotFound();
        }
        $this->asUser($intruder, 'POST', $this->eventUrl('edge/servers'), ['name' => 'Vreemd'])->assertNotFound();
        $this->asUser($intruder, 'POST', $this->eventUrl('edge/servers/'.$this->server['uuid'].'/revoke'))->assertNotFound();
        $this->asUser($intruder, 'POST', $this->eventUrl('edge/allocations/'.$grant['allocation'].'/recall'))->assertNotFound();

        // Inside B's own organization A's ids do not resolve either.
        $eventB = $this->event($orgB, [], EventStatus::Live);
        $this->asUser($intruder, 'POST', $this->eventUrl('edge/servers/'.$this->server['uuid'].'/revoke', $eventB))->assertNotFound();
        $this->asUser($intruder, 'POST', $this->eventUrl('edge/devices/'.$this->device['uuid'].'/revoke', $eventB))->assertNotFound();
        $this->asUser($intruder, 'POST', $this->eventUrl('edge/allocations/'.$grant['allocation'].'/recall', $eventB))->assertNotFound();
        $this->asUser($intruder, 'POST', $this->eventUrl('edge/devices', $eventB), ['terminal' => $this->terminal()->uuid, 'name' => 'x'])->assertNotFound();

        $this->edge('GET', 'config')->assertOk(); // A's server is untouched
    }

    public function test_staff_without_pos_management_cannot_manage_the_event_network(): void
    {
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $staff, SystemRoles::EVENT_STAFF);
        $this->asUser($staff, 'GET', $this->eventUrl('edge/servers'))->assertForbidden();
        $this->asUser($staff, 'POST', $this->eventUrl('edge/servers'), ['name' => 'X'])->assertForbidden();
        $this->asUser($staff, 'PUT', $this->eventUrl('edge/policy'), ['max_transaction_amount' => 100000])->assertForbidden();
    }

    public function test_a_local_server_token_is_not_a_user_or_visitor_credential(): void
    {
        $this->enrollServer();
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        $this->json('GET', self::API.'/me', [], ['Authorization' => 'Bearer '.$this->server['token']])->assertUnauthorized();
        $this->json('GET', self::API.'/visitor/wallets', [], ['Authorization' => 'Bearer '.$this->server['token']])->assertUnauthorized();
        $this->json('GET', $this->eventUrl('edge/servers'), [], ['Authorization' => 'Bearer '.$this->server['token']])->assertUnauthorized();
    }
}
