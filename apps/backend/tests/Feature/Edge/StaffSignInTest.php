<?php

namespace Tests\Feature\Edge;

use EventOS\Modules\Catalog\Models\ProductCategory;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Database\Factories\UserFactory;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\Support\PosPin;
use Tests\Concerns\InteractsWithEdge;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/**
 * Sprint 7: staff sign in on POS devices with a kassa-PIN that the local server verifies against
 * the signed edge config (also offline), and every offline sale names its cashier.
 */
class StaffSignInTest extends TestCase
{
    use InteractsWithEdge, InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    private function staff(?Terminal $terminal = null, bool $wholePointOfSale = true, ?string $pin = '583920'): User
    {
        $user = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $user, SystemRoles::EVENT_STAFF);
        $this->assignToTerminal($user, $terminal ?? $this->terminal(), $wholePointOfSale);
        if ($pin !== null) {
            $user->forceFill(['pos_pin_hash' => PosPin::hash($pin)])->save();
        }

        return $user;
    }

    /** @return array<string, mixed> decoded body of the signed config */
    private function config(): array
    {
        return json_decode($this->edge('GET', 'config')->assertOk()->json('data.data'), true);
    }

    /** @return list<array<string, mixed>> */
    private function staffOf(array $config, Terminal $terminal): array
    {
        foreach ($config['points_of_sale'] as $pos) {
            foreach ($pos['terminals'] as $t) {
                if ($t['uuid'] === $terminal->uuid) {
                    return $t['staff'];
                }
            }
        }
        $this->fail('terminal not in config');
    }

    public function test_a_user_sets_a_six_digit_kassa_pin_with_their_password(): void
    {
        $user = $this->member($this->org, SystemRoles::STAFF);
        $url = self::API.'/me/pos-pin';

        $this->asUser($user, 'PUT', $url, ['current_password' => 'wrong', 'pin' => '583920', 'pin_confirmation' => '583920'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        foreach (['1234', '12345a', '111111', '123456', '987654', '121212', '901234'] as $weak) {
            $this->asUser($user, 'PUT', $url, ['current_password' => UserFactory::PASSWORD, 'pin' => $weak, 'pin_confirmation' => $weak])->assertUnprocessable()->assertJsonValidationErrors('pin');
        }
        $this->asUser($user, 'PUT', $url, ['current_password' => UserFactory::PASSWORD, 'pin' => '583920', 'pin_confirmation' => '583921'])->assertUnprocessable();

        $this->asUser($user, 'PUT', $url, ['current_password' => UserFactory::PASSWORD, 'pin' => '583920', 'pin_confirmation' => '583920'])->assertNoContent();
        $user->refresh();
        $this->assertTrue(password_verify('583920', $user->pos_pin_hash));
        $this->assertStringStartsWith('$2y$10$', $user->pos_pin_hash, 'bcrypt with the cost the local server expects');
        $me = $this->asUser($user, 'GET', self::API.'/me')->assertOk();
        $me->assertJsonPath('data.pos_pin_set', true);
        $this->assertStringNotContainsString('pos_pin_hash', $me->getContent());

        $this->asUser($user, 'DELETE', $url)->assertNoContent();
        $this->assertNull($user->refresh()->pos_pin_hash);
    }

    public function test_the_signed_config_lists_who_may_work_each_terminal_with_their_pin_hash(): void
    {
        $terminal = $this->terminal();
        $other = $this->inOrgCreate(fn () => Terminal::query()->create(['event_id' => $this->liveEvent->id, 'point_of_sale_id' => $terminal->point_of_sale_id, 'name' => 'Terminal 2']));
        $elsewhere = $this->inOrgCreate(function () {
            $pos = PointOfSale::query()->create(['event_id' => $this->liveEvent->id, 'name' => 'Foodstand', 'type' => 'food']);

            return Terminal::query()->create(['event_id' => $this->liveEvent->id, 'point_of_sale_id' => $pos->id, 'name' => 'Food 1']);
        });

        $wholeBar = $this->staff($terminal);
        $oneTerminal = $this->staff($other, false);
        $noPin = $this->staff($terminal, true, null);
        $food = $this->staff($elsewhere, false);
        $manager = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $manager, SystemRoles::EVENT_EVENT_MANAGER);
        $manager->forceFill(['pos_pin_hash' => PosPin::hash('740392')])->save();
        // A member of another organization with a PIN never appears.
        $stranger = $this->member($this->organization(), SystemRoles::ORGANIZATION_ADMIN);
        $stranger->forceFill(['pos_pin_hash' => PosPin::hash('740392')])->save();

        $this->enrollServer();
        $config = $this->config();

        $names = fn (Terminal $t) => collect($this->staffOf($config, $t))->pluck('user')->sort()->values()->all();
        $this->assertSame(collect([$wholeBar->uuid, $manager->uuid])->sort()->values()->all(), $names($terminal));
        $this->assertSame(collect([$wholeBar->uuid, $oneTerminal->uuid, $manager->uuid])->sort()->values()->all(), $names($other));
        $this->assertSame(collect([$food->uuid, $manager->uuid])->sort()->values()->all(), $names($elsewhere));
        $this->assertNotContains($noPin->uuid, $names($terminal), 'no PIN, no sign-in on a device');
        $this->assertStringNotContainsString($stranger->uuid, json_encode($config));

        $entry = collect($this->staffOf($config, $terminal))->firstWhere('user', $wholeBar->uuid);
        $this->assertSame($wholeBar->name, $entry['name']);
        $this->assertTrue(password_verify('583920', $entry['pin_hash']));

        // Revoking the assignment or the PIN reaches the local server with the next config version.
        $version = $this->edge('GET', 'config')->json('data.version');
        $this->asUser($wholeBar, 'DELETE', self::API.'/me/pos-pin')->assertNoContent();
        $this->assertNotSame($version, $this->edge('GET', 'config')->json('data.version'));
        $this->assertNotContains($wholeBar->uuid, collect($this->staffOf($this->config(), $terminal))->pluck('user')->all());
    }

    public function test_the_signed_config_carries_categories_for_the_pos_grid(): void
    {
        $category = $this->inOrgCreate(fn () => ProductCategory::query()->create(['event_id' => $this->liveEvent->id, 'name' => 'Bieren', 'sort_order' => 1]));
        $beer = $this->product(350, '21', 100, 'Pils');
        $beer->forceFill(['product_category_id' => $category->id])->save();
        $this->product(200, '6', 0, 'Water');

        $this->enrollServer();
        $config = $this->config();
        $this->assertSame([['uuid' => $category->uuid, 'name' => 'Bieren']], $config['categories']);
        $catalog = collect($config['points_of_sale'][0]['catalog'])->keyBy('name');
        $this->assertSame($category->uuid, $catalog['Pils']['category']);
        $this->assertNull($catalog['Water']['category']);
    }

    public function test_an_offline_sale_names_the_cashier_the_local_server_signed_in(): void
    {
        $this->topUpOnline(20000);
        $this->createQr();
        $cashier = $this->staff();
        $food = $this->staff($this->inOrgCreate(function () {
            $pos = PointOfSale::query()->create(['event_id' => $this->liveEvent->id, 'name' => 'Foodstand', 'type' => 'food']);

            return Terminal::query()->create(['event_id' => $this->liveEvent->id, 'point_of_sale_id' => $pos->id, 'name' => 'Food 1']);
        }), false);
        $stranger = $this->member($this->organization(), SystemRoles::ORGANIZATION_ADMIN);
        $this->enrollServer();
        $this->enrollDevice();
        $allocation = $this->allocate()[0]['allocation'];
        $beer = $this->product(350);

        $ok = $this->sync([$this->record($allocation, [['product' => $beer, 'qty' => 1]], ['staff' => $cashier->uuid])])->assertOk()->json('data.results.0');
        $this->assertSame('accepted', $ok['status']);
        $this->assertSame([], $ok['flags'] ?? []);
        $this->assertSame($cashier->id, Sale::acrossTenants()->where('uuid', $ok['sale'])->value('user_id'));

        // Money the local server already authorized is booked; a doubtful cashier is flagged.
        foreach ([[$food->uuid, 'staff_not_allowed'], [$stranger->uuid, 'staff_not_allowed'], [null, 'staff_missing']] as [$staff, $flag]) {
            $result = $this->sync([$this->record($allocation, [['product' => $beer, 'qty' => 1]], $staff === null ? [] : ['staff' => $staff])])->assertOk()->json('data.results.0');
            $this->assertSame('accepted', $result['status']);
            $this->assertContains($flag, $result['flags']);
            $this->assertNull(Sale::acrossTenants()->where('uuid', $result['sale'])->value('user_id'));
        }

        $this->sync([$this->record($allocation, [['product' => $beer, 'qty' => 1]], ['staff' => 'not-a-uuid'])])->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')->assertJsonPath('data.results.0.code', 'malformed');
        // The malformed record is quarantined: the only difference, never booked.
        $run = $this->reconcile();
        $this->assertSame(['offline_sync'], array_values(array_unique(array_column($run->discrepancies, 'check'))));
        $this->assertSame(1, $run->totals['offline_quarantined']);
    }

    private function inOrgCreate(callable $callback): mixed
    {
        return $this->tenant()->runAs($this->org, $callback);
    }
}
