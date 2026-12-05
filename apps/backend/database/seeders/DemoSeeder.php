<?php

namespace Database\Seeders;

use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductCategory;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Events\Models\EventUser;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Pos\Enums\PointOfSaleType;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\SaleItem;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\Models\TerminalAssignment;
use EventOS\Modules\Pos\Support\PosPin;
use EventOS\Modules\Pos\Support\SaleCalculator;
use EventOS\Modules\Tenancy\Actions\ChangeOrganizationStatus;
use EventOS\Modules\Tenancy\Actions\CreateOrganization;
use EventOS\Modules\Tenancy\Actions\InviteMember;
use EventOS\Modules\Tenancy\Actions\StoreOrganizationLogo;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\SelectEventWallet;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Demo data for local development and demos (never production, see eventos:demo).
 *
 *  - "Zomerklanken vzw": the working demo organization with branding, a team and events.
 *  - "Stadsfeesten Noord": a second organization, to show that tenants never see each other.
 *  - A Platform Superadmin.
 *  - A visitor (visitor app) with a wallet and some ledger transactions on the festival.
 *
 * All accounts share the password in DemoSeeder::PASSWORD.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'EventOS-demo-2027';

    /** Kassa-PIN of the demo staff (POS app sign-in, Sprint 7). */
    public const POS_PIN = '246810';

    public const ORGANIZATION_SLUG = 'zomerklanken';

    /** @var array<string, string> */
    public const ACCOUNTS = [
        'platform' => 'admin@eventos.test',
        'organization_admin' => 'beheerder@zomerklanken.test',
        'event_manager' => 'eventmanager@zomerklanken.test',
        'staff' => 'medewerker@zomerklanken.test',
        'other_organization' => 'beheerder@stadsfeesten-noord.test',
        'visitor' => 'bezoeker@eventos.test',
    ];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly CreateOrganization $createOrganization,
        private readonly ChangeOrganizationStatus $changeStatus,
        private readonly ChangeSubscription $changeSubscription,
        private readonly InviteMember $invite,
        private readonly StoreOrganizationLogo $storeLogo,
        private readonly SelectEventWallet $selectEvent,
        private readonly LedgerService $ledger,
    ) {}

    public function run(): void
    {
        $this->call(DatabaseSeeder::class);

        $platformAdmin = $this->user('Platform Beheer', self::ACCOUNTS['platform']);
        $platformAdmin->forceFill(['is_platform_admin' => true])->save();

        $admin = $this->user('Sara Peeters', self::ACCOUNTS['organization_admin']);
        $manager = $this->user('Jonas Maes', self::ACCOUNTS['event_manager']);
        $staff = $this->user('Lotte Janssens', self::ACCOUNTS['staff']);
        $bar = $this->user('Ahmed El Amrani', 'bar@zomerklanken.test');

        // --- Demo organization -------------------------------------------------------
        $org = $this->organization([
            'name' => 'Zomerklanken vzw', 'slug' => self::ORGANIZATION_SLUG, 'legal_name' => 'Zomerklanken vzw',
            'vat_number' => 'BE0123456749', 'country' => 'BE',
        ], $admin, $platformAdmin);

        $this->tenant->runAs($org, function () use ($org, $admin, $manager, $staff, $bar): void {
            $this->membership($manager, SystemRoles::EVENT_MANAGER, $admin);
            $this->membership($staff, SystemRoles::STAFF, $admin);
            $this->membership($bar, SystemRoles::STAFF, $admin);

            $branding = Branding::query()->firstOrCreate([], [
                'display_name' => 'Zomerklanken', 'primary_color' => '#E11D48', 'accent_color' => '#F59E0B',
            ]);
            $this->storeLogo->handle($org, $branding, $this->logo('ZK', [225, 29, 72], [245, 158, 11]));

            $festival = $this->event([
                'name' => 'Zomerklanken Festival 2027', 'slug' => 'zomerklanken-festival-2027',
                'description' => "Driedaags muziekfestival in het Citadelpark met drie podia, foodtrucks en een kinderdorp.\nCashless betalen met polsbandjes.",
                'venue' => 'Citadelpark', 'address_line' => 'Citadelpark', 'postal_code' => '9000', 'city' => 'Gent', 'country' => 'BE',
                'visitor_info' => "Deuren open om 14:00. Toegang via de ingang aan de Charles de Kerchovelaan.\nBetalen kan enkel cashless: laad je wallet op in de app of aan de oplaadpunten.\nHerbruikbare bekers: € 1 waarborg, terug aan elke bar.\nEHBO-post naast podium 2.",
                'latitude' => 51.038_430, 'longitude' => 3.722_440,
                'starts_at' => $this->date('2027-07-09 14:00'), 'ends_at' => $this->date('2027-07-11 23:59'),
            ], EventStatus::Published, $admin);

            $this->event([
                'name' => 'Winterklanken 2027', 'slug' => 'winterklanken-2027',
                'description' => 'Indoor winterconcert met glühwein en lokale bands.',
                'venue' => 'Handelsbeurs Concertzaal', 'address_line' => 'Kouter 29', 'postal_code' => '9000', 'city' => 'Gent', 'country' => 'BE',
                'starts_at' => $this->date('2027-12-18 19:00'), 'ends_at' => $this->date('2027-12-19 02:00'),
            ], EventStatus::Draft, $manager);

            $this->event([
                'name' => 'Zomerklanken Festival 2026', 'slug' => 'zomerklanken-festival-2026',
                'venue' => 'Citadelpark', 'city' => 'Gent', 'country' => 'BE',
                'starts_at' => $this->date('2026-07-10 14:00'), 'ends_at' => $this->date('2026-07-12 23:59'),
            ], EventStatus::Archived, $admin);

            $this->assign($festival, $manager, SystemRoles::EVENT_EVENT_MANAGER);
            $this->assign($festival, $staff, SystemRoles::EVENT_STAFF);
            $this->assign($festival, $bar, SystemRoles::EVENT_STAFF);
            $this->pointsOfSale($festival, $staff, $bar, $admin);
        });

        $this->visitorWallet($org);

        $this->changeSubscription->handle($org, Plan::query()->where('key', 'pro')->sole(), SubscriptionStatus::Active);

        Notification::fake(); // the demo invitation is created, but no mail is sent
        $this->tenant->runAs($org, fn () => $this->invite->handle($org, 'nieuwe.vrijwilliger@example.com', Role::findByKey(SystemRoles::STAFF), $admin));

        // --- Second organization (isolation demo) ------------------------------------
        $otherAdmin = $this->user('Bram Willems', self::ACCOUNTS['other_organization']);
        $other = $this->organization([
            'name' => 'Stadsfeesten Noord', 'slug' => 'stadsfeesten-noord', 'country' => 'BE',
        ], $otherAdmin, $platformAdmin);

        $this->tenant->runAs($other, function () use ($other, $otherAdmin): void {
            $branding = Branding::query()->firstOrCreate([], ['primary_color' => '#0F766E', 'accent_color' => '#84CC16']);
            $this->storeLogo->handle($other, $branding, $this->logo('SN', [15, 118, 110], [132, 204, 22]));

            $this->event([
                'name' => 'Stadsfeesten Noord 2027', 'slug' => 'stadsfeesten-noord-2027',
                'venue' => 'Marktplein', 'city' => 'Antwerpen', 'country' => 'BE',
                'starts_at' => $this->date('2027-08-20 12:00'), 'ends_at' => $this->date('2027-08-22 23:00'),
            ], EventStatus::Published, $otherAdmin);
        });

        // --- A pending (not yet activated) organization, for the Platform Admin -------
        $pendingOwner = $this->user('Eva De Smet', 'info@jeugdhuis-demo.test');
        $this->createOrganization->handle(['name' => 'Jeugdhuis De Kelder', 'slug' => 'jeugdhuis-de-kelder', 'country' => 'BE'], $pendingOwner, $pendingOwner);
    }

    /**
     * Demo visitor with a wallet on the festival: top-up € 50, sale € 9 at the main bar (incl. € 1 cup
     * deposit), € 10 reserved for offline payments, cup returned (+ € 1).
     * Result: € 32 available, € 10 reserved. Booked through the ledger like real transactions.
     */
    private function visitorWallet(Organization $org): void
    {
        $visitor = Visitor::query()->firstOrCreate(['email' => self::ACCOUNTS['visitor']], [
            'name' => 'Noor Vermeulen', 'password' => self::PASSWORD, 'locale' => 'nl',
        ]);
        $visitor->forceFill(['email_verified_at' => now()])->save();

        $festival = Event::acrossTenants()->where('organization_id', $org->id)->where('slug', 'zomerklanken-festival-2027')->sole();
        $wallet = ($this->selectEvent)($visitor, $festival)['wallet'];
        $this->tenant->clear();

        $this->tenant->runAs($org, function () use ($festival, $wallet): void {
            $entry = fn (string $type, string $description, string $at) => new JournalEntryDraft(
                $festival, $type, 'demo', (string) Str::uuid7(), $description, $this->date($at),
            );

            $this->ledger->post($entry('topup', 'Opwaardering aan de kassa (cash)', '2027-07-09 13:12')
                ->debit(AccountCode::Cash, 5000)->credit(AccountCode::WalletCredit, 5000, $wallet));
            $this->demoSale($festival, $wallet, $this->date('2027-07-09 15:40'));
            $this->ledger->post($entry('offline_reservation', 'Gereserveerd voor offline betalen', '2027-07-09 16:05')
                ->debit(AccountCode::WalletCredit, 1000, $wallet)->credit(AccountCode::OfflineReserved, 1000, $wallet));
            $this->ledger->post($entry('deposit_return', 'Beker teruggebracht', '2027-07-09 18:20')
                ->debit(AccountCode::DepositLiability, 100)->credit(AccountCode::WalletCredit, 100, $wallet));
        });
    }

    /**
     * Catalog and POS of the festival: two bars and a food stand with terminals, categories,
     * products with prices (one VIP override) and the staff assigned to their terminals.
     */
    private function pointsOfSale(Event $festival, User $staff, User $barVolunteer, User $admin): void
    {
        $categories = [];
        foreach (['Bieren' => 1, 'Frisdranken' => 2, 'Eten' => 3, 'Bekers' => 4] as $name => $order) {
            $categories[$name] = ProductCategory::query()->create(['event_id' => $festival->id, 'name' => $name, 'sort_order' => $order]);
        }
        $catalog = [
            // name, category, VAT, deposit, price, sku
            ['Pils 25cl', 'Bieren', '21', 50, 300, 'PILS-25'],
            ['Speciaalbier 33cl', 'Bieren', '21', 50, 450, 'SPEC-33'],
            ['Frisdrank', 'Frisdranken', '21', 0, 200, 'FRIS'],
            ['Water', 'Frisdranken', '6', 0, 200, 'WATER'],
            ['Frietjes', 'Eten', '6', 0, 450, 'FRIET'],
            ['Veggie burger', 'Eten', '6', 0, 900, 'BURGER-V'],
            ['Herbruikbare beker', 'Bekers', '0', 0, 100, 'BEKER'],
        ];
        $products = [];
        foreach ($catalog as $i => [$name, $category, $vat, $deposit, $price, $sku]) {
            $products[$name] = Product::query()->create([
                'event_id' => $festival->id, 'product_category_id' => $categories[$category]->id, 'name' => $name,
                'sku' => $sku, 'vat_rate' => $vat, 'deposit_amount' => $deposit, 'sort_order' => $i,
            ]);
            ProductPrice::query()->create(['product_id' => $products[$name]->id, 'amount' => $price, 'valid_from' => $this->date('2027-06-01 09:00'), 'created_by_user_id' => $admin->id]);
        }

        $points = [
            ['Hoofdbar', PointOfSaleType::Bar, 'Naast podium 1', 3, ['Pils 25cl', 'Speciaalbier 33cl', 'Frisdrank', 'Water', 'Herbruikbare beker']],
            ['VIP-bar', PointOfSaleType::Bar, 'VIP-tent', 1, ['Pils 25cl', 'Speciaalbier 33cl', 'Frisdrank', 'Water']],
            ['Foodstand Frit & Co', PointOfSaleType::Food, 'Foodcourt', 2, ['Frietjes', 'Veggie burger', 'Frisdrank', 'Water']],
        ];
        foreach ($points as [$name, $type, $location, $terminals, $sells]) {
            $pos = PointOfSale::query()->create(['event_id' => $festival->id, 'name' => $name, 'type' => $type, 'location' => $location]);
            for ($n = 1; $n <= $terminals; $n++) {
                Terminal::query()->create(['event_id' => $festival->id, 'point_of_sale_id' => $pos->id, 'name' => 'Terminal '.$n]);
            }
            foreach ($sells as $order => $product) {
                $pos->products()->attach($products[$product]->id, ['organization_id' => $festival->organization_id, 'sort_order' => $order]);
            }
            if ($name === 'VIP-bar') {
                ProductPrice::query()->create(['product_id' => $products['Speciaalbier 33cl']->id, 'point_of_sale_id' => $pos->id, 'amount' => 500, 'valid_from' => $this->date('2027-06-01 09:00'), 'created_by_user_id' => $admin->id]);
            }
        }

        $hoofdbar = PointOfSale::query()->where('event_id', $festival->id)->where('name', 'Hoofdbar')->sole();
        $food = PointOfSale::query()->where('event_id', $festival->id)->where('name', 'Foodstand Frit & Co')->sole();
        // The staff member works the whole main bar; the bar volunteer one terminal of the food stand.
        TerminalAssignment::query()->create(['event_id' => $festival->id, 'point_of_sale_id' => $hoofdbar->id, 'user_id' => $staff->id, 'assigned_by_user_id' => $admin->id]);
        TerminalAssignment::query()->create([
            'event_id' => $festival->id, 'point_of_sale_id' => $food->id, 'terminal_id' => $food->terminals()->orderBy('id')->value('id'),
            'user_id' => $barVolunteer->id, 'assigned_by_user_id' => $admin->id,
        ]);
        // Kassa-PIN for everyone who works a terminal in the demo (the event manager may use all of them).
        foreach ([$staff, $barVolunteer, User::query()->where('email', self::ACCOUNTS['event_manager'])->sole()] as $cashier) {
            $cashier->forceFill(['pos_pin_hash' => PosPin::hash(self::POS_PIN), 'pos_pin_changed_at' => now()])->save();
        }
    }

    /** The demo visitor's sale at the main bar: 2× pils (with cup deposit) and a soft drink. */
    private function demoSale(Event $festival, Wallet $wallet, Carbon $at): void
    {
        $terminal = Terminal::query()->where('event_id', $festival->id)->whereHas('pointOfSale', fn ($q) => $q->where('name', 'Hoofdbar'))->orderBy('id')->firstOrFail();
        $cashier = User::query()->where('email', self::ACCOUNTS['staff'])->sole();
        $products = Product::query()->where('event_id', $festival->id)->whereIn('name', ['Pils 25cl', 'Frisdrank'])->get()->keyBy('name');
        $lines = [];
        foreach ([['Pils 25cl', 2], ['Frisdrank', 1]] as [$name, $quantity]) {
            $product = $products[$name];
            $price = ProductPrice::query()->where('product_id', $product->id)->whereNull('point_of_sale_id')->whereNull('valid_until')->sole();
            $lines[] = ['product' => $product, 'price' => $price, 'description' => $product->name, 'quantity' => $quantity,
                'unit_price' => $price->amount, 'vat_rate' => $product->vat_rate, 'deposit' => $product->deposit_amount];
        }
        $cart = SaleCalculator::compute($lines);

        $sale = new Sale([
            'event_id' => $festival->id, 'point_of_sale_id' => $terminal->point_of_sale_id, 'terminal_id' => $terminal->id, 'number' => 1,
            'wallet_id' => $wallet->id, 'user_id' => $cashier->id, 'amount' => $cart['amount'], 'vat_amount' => $cart['vat'],
            'deposit_amount' => $cart['deposit'], 'currency' => $wallet->currency, 'idempotency_key' => 'demo-sale-'.Str::random(20),
        ]);
        $sale->uuid = (string) Str::uuid7();
        $sale->journal_entry_id = $this->ledger->post(
            (new JournalEntryDraft($festival, 'sale', 'sale', $sale->uuid, 'Verkoop Hoofdbar / Terminal 1 #1', $at))
                ->debit(AccountCode::WalletCredit, $cart['amount'], $wallet)
                ->credit(AccountCode::Revenue, $cart['net'])->credit(AccountCode::VatPayable, $cart['vat'])->credit(AccountCode::DepositLiability, $cart['deposit'])
                ->by('user', $cashier->uuid)
        )->id;
        $sale->created_at = $sale->updated_at = $at;
        $sale->save();
        foreach ($cart['lines'] as $i => $line) {
            SaleItem::query()->create([
                'sale_id' => $sale->id, 'product_id' => $lines[$i]['product']->id, 'product_price_id' => $lines[$i]['price']->id,
                'description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'vat_rate' => $line['vat_rate'],
                'deposit' => $line['deposit'], 'line_total' => $line['line_total'], 'vat_amount' => $line['vat_amount'], 'created_at' => $at,
            ]);
        }
        $terminal->forceFill(['last_sale_number' => 1, 'last_used_at' => $at])->save();
    }

    private function user(string $name, string $email): User
    {
        $user = User::query()->firstOrCreate(['email' => $email], [
            'name' => $name, 'password' => self::PASSWORD, 'locale' => 'nl',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /** @param array<string, string> $attributes */
    private function organization(array $attributes, User $owner, User $platformAdmin): Organization
    {
        $organization = $this->createOrganization->handle($attributes + [
            'default_currency' => 'EUR', 'default_timezone' => 'Europe/Brussels', 'default_locale' => 'nl',
        ], $platformAdmin, $owner);

        return $this->changeStatus->handle($organization, OrganizationStatus::Active, 'Demo-organisatie');
    }

    private function membership(User $user, string $role, User $inviter): void
    {
        Membership::query()->create([
            'user_id' => $user->id, 'role_id' => Role::findByKey($role)->id, 'status' => MembershipStatus::Active,
            'invited_by_user_id' => $inviter->id, 'joined_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function event(array $attributes, EventStatus $status, User $creator): Event
    {
        $event = new Event($attributes + ['timezone' => 'Europe/Brussels', 'currency' => 'EUR']);
        $event->slug = $attributes['slug'];
        $event->forceFill(['status' => $status, 'status_changed_at' => now(), 'created_by_user_id' => $creator->id])->save();

        return $event;
    }

    private function assign(Event $event, User $user, string $role): void
    {
        EventUser::query()->create(['event_id' => $event->id, 'user_id' => $user->id, 'role_id' => Role::findByKey($role)->id]);
    }

    private function date(string $local): Carbon
    {
        return Carbon::parse($local, 'Europe/Brussels')->utc();
    }

    /** A simple generated logo: a rounded tile with initials (GD, no external assets). */
    private function logo(string $initials, array $background, array $accent): UploadedFile
    {
        $size = 256;
        $image = imagecreatetruecolor($size, $size);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        $bg = imagecolorallocate($image, ...$background);
        $ac = imagecolorallocate($image, ...$accent);

        imagefilledellipse($image, 128, 128, 248, 248, $bg);
        imagefilledellipse($image, 196, 60, 56, 56, $ac);

        // Built-in GD font 5, scaled up for the initials.
        $text = imagecreatetruecolor(24, 16);
        imagesavealpha($text, true);
        imagefill($text, 0, 0, imagecolorallocatealpha($text, 0, 0, 0, 127));
        imagestring($text, 5, 3, 0, $initials, imagecolorallocate($text, 255, 255, 255));
        imagecopyresampled($image, $text, 44, 76, 0, 0, 168, 112, 24, 16);

        $path = tempnam(sys_get_temp_dir(), 'logo').'.png';
        imagepng($image, $path);

        return new UploadedFile($path, 'logo.png', 'image/png', null, true);
    }
}
