<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Console;

use Database\Seeders\DemoSeeder;
use EventOS\Modules\Edge\Actions\ManageEnrollment;
use EventOS\Modules\Edge\Models\OfflinePolicy;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\ManageQrCode;
use EventOS\Modules\Wallet\Actions\SelectEventWallet;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Prepares the cloud side of the offline simulations (apps/local-server/tool/simulate.dart):
 * demo festival, visitor wallets with credit and QR secrets, a local server registration code
 * and POS device codes. Prints JSON. Never available in production: it hands out QR secrets.
 */
final class EdgeSimulationSetupCommand extends Command
{
    protected $signature = 'eventos:edge:simulation-setup {--credits=20000,20000,20000 : Credit per wallet in cents (one wallet per value)} {--devices=3} {--cashiers=0 : Extra organization admins with an API token each (load tests)} {--policy= : JSON with offline policy overrides}';

    protected $description = 'Prepare data for the Local Server simulations and print it as JSON (not in production)';

    public function handle(TenantContext $tenant, SelectEventWallet $select, ManageQrCode $qr, ManageEnrollment $enrollment, LedgerService $ledger): int
    {
        if ($this->laravel->isProduction()) {
            $this->error('Simulation data is never created in production.');

            return self::FAILURE;
        }
        if (! Organization::query()->where('slug', DemoSeeder::ORGANIZATION_SLUG)->exists()) {
            $this->callSilently('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
        }
        $org = Organization::query()->where('slug', DemoSeeder::ORGANIZATION_SLUG)->sole();
        $admin = User::query()->where('email', DemoSeeder::ACCOUNTS['organization_admin'])->sole();
        $staffUser = User::query()->where('email', DemoSeeder::ACCOUNTS['staff'])->sole();
        $volunteer = User::query()->where('email', 'bar@zomerklanken.test')->sole();
        $event = Event::acrossTenants()->where('organization_id', $org->id)->where('slug', 'zomerklanken-festival-2027')->sole();

        $wallets = [];
        foreach (array_map('intval', explode(',', (string) $this->option('credits'))) as $i => $credit) {
            $visitor = Visitor::query()->create(['name' => 'Simulatie bezoeker '.($i + 1), 'email' => 'sim-'.Str::lower(Str::random(10)).'@sim.test', 'password' => Str::random(24), 'locale' => 'nl']);
            $wallet = $select($visitor, $event)['wallet'];
            $tenant->clear();
            $issued = $tenant->runAs($org, function () use ($ledger, $event, $wallet, $qr, $visitor, $credit): array {
                $ledger->post((new JournalEntryDraft($event, 'topup', 'simulation', (string) Str::uuid7(), 'Opwaardering aan de kassa (simulatie)'))
                    ->debit(AccountCode::Cash, $credit)->credit(AccountCode::WalletCredit, $credit, $wallet));

                return $qr->issue($visitor, $wallet, null);
            });
            $wallets[] = ['wallet' => $wallet->uuid, 'medium' => $issued['medium']->uuid, 'secret' => $issued['secret'], 'credit' => $credit];
        }

        $result = $tenant->runAs($org, function () use ($enrollment, $event, $admin): array {
            $policy = json_decode((string) ($this->option('policy') ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
            if ($policy !== []) {
                OfflinePolicy::query()->updateOrCreate(['event_id' => $event->id], array_intersect_key($policy, array_flip(OfflinePolicy::FIELDS)) + OfflinePolicy::defaults());
            }
            $server = $enrollment->registerServer($event, 'Simulatie LS '.Str::random(4), $admin);
            $bar = PointOfSale::query()->where('event_id', $event->id)->where('name', 'Hoofdbar')->sole();
            $terminals = Terminal::query()->where('point_of_sale_id', $bar->id)->orderBy('id')->get();
            $devices = [];
            for ($i = 0; $i < (int) $this->option('devices'); $i++) {
                $terminal = $terminals[$i % $terminals->count()];
                $device = $enrollment->registerDevice($event, $terminal, 'Simulatie kassa '.($i + 1), $admin);
                $devices[] = ['code' => $device['code'], 'device' => $device['device']->uuid, 'terminal' => $terminal->uuid, 'ca_certificate' => $device['ca_certificate']];
            }

            return ['server_code' => $server['code'], 'server' => $server['server']->uuid, 'devices' => $devices];
        });

        // Load tests (infra/load): one principal per simulated cashier, as at a real festival,
        // so the per-user rate limit applies per cashier and not to the whole test.
        $cashiers = [];
        $bar = $tenant->runAs($org, fn () => PointOfSale::query()->where('event_id', $event->id)->where('name', 'Hoofdbar')->sole());
        for ($i = 0; $i < (int) $this->option('cashiers'); $i++) {
            $user = User::query()->forceCreate(['uuid' => (string) Str::uuid7(), 'name' => 'Loadtest kassier '.($i + 1), 'email' => 'load-'.Str::lower(Str::random(10)).'@sim.test', 'password' => Str::random(32)]);
            $tenant->runAs($org, fn () => Membership::query()->create([
                'user_id' => $user->id, 'role_id' => Role::findByKey(SystemRoles::ORGANIZATION_ADMIN)->id, 'status' => MembershipStatus::Active, 'joined_at' => now(),
            ]));
            $cashiers[] = $user->createToken('load-test')->plainTextToken;
        }
        $products = $tenant->runAs($org, fn () => $bar->products()->get(['products.uuid', 'products.name'])->map(fn ($p) => ['id' => $p->uuid, 'name' => $p->name])->values()->all());
        $terminals = $tenant->runAs($org, fn () => Terminal::query()->where('point_of_sale_id', $bar->id)->orderBy('id')->pluck('uuid')->all());

        $this->line(json_encode([
            'cashiers' => $cashiers,
            'terminals' => $terminals,
            'products' => $products,
            'organization' => $org->uuid,
            'event' => $event->uuid,
            'organizer_token' => $admin->createToken('edge-simulation')->plainTextToken,
            'wallets' => $wallets,
            // Sprint 7: kassa-PIN sign-in. The staff member works the whole main bar; the volunteer
            // only a food stand terminal (must be refused at the main bar); the manager sets up devices.
            'staff' => ['user' => $staffUser->uuid, 'name' => $staffUser->name, 'pin' => DemoSeeder::POS_PIN],
            'other_staff' => ['user' => $volunteer->uuid, 'name' => $volunteer->name, 'pin' => DemoSeeder::POS_PIN],
            'manager' => ['email' => DemoSeeder::ACCOUNTS['event_manager'], 'password' => DemoSeeder::PASSWORD],
        ] + $result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
