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
use EventOS\Modules\Experience\Models\Artist;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\FaqItem;
use EventOS\Modules\Experience\Models\InfoPage;
use EventOS\Modules\Experience\Models\NewsPost;
use EventOS\Modules\Experience\Models\Performance;
use EventOS\Modules\Experience\Models\Stage;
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
            $this->experience($festival, $admin);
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

    /** Visitor app content of the festival: languages, program, FAQ, info and news. */
    private function experience(Event $festival, User $admin): void
    {
        EventExperience::for($festival)->update([
            'locales' => ['nl', 'en', 'fr'], 'default_locale' => 'nl',
            'contact' => [
                'email' => 'info@zomerklanken.example', 'phone' => '+32 9 123 45 67', 'emergency_phone' => '+32 9 765 43 21',
                'website' => 'https://zomerklanken.example', 'address' => 'Citadelpark, 9000 Gent', 'hours' => 'Infopunt open van 13:00 tot 01:00',
                'socials' => ['instagram' => 'https://instagram.com/zomerklanken.example'],
            ],
        ]);

        $stages = [];
        foreach ([
            ['nl' => 'Hoofdpodium', 'en' => 'Main stage', 'fr' => 'Scène principale', '#E11D48'],
            ['nl' => 'Bostent', 'en' => 'Forest tent', 'fr' => 'Chapiteau de la forêt', '#059669'],
            ['nl' => 'Kiosk', 'en' => 'Kiosk', 'fr' => 'Kiosque', '#7C3AED'],
        ] as $i => $stage) {
            $color = array_pop($stage);
            $stages[] = Stage::query()->create(['event_id' => $festival->id, 'name' => $stage, 'color' => $color, 'sort_order' => $i * 10]);
        }

        $artists = [];
        foreach ([
            ['De Nachtegalen', 'Indiepop', 'BE'], ['Lumen Collective', 'Electronic', 'NL'], ['Rosa Vermeer', 'Singer-songwriter', 'BE'],
            ['Brass Against Time', 'Brass', 'FR'], ['Kid Kosmos', 'Hiphop', 'BE'], ['The Velvet Hours', 'Rock', 'GB'],
            ['Sonja & de Zondagen', 'Folk', 'BE'], ['Ostend Lights', 'House', 'BE'], ['Mirela', 'World', 'PT'],
        ] as [$name, $genre, $country]) {
            $artists[] = Artist::query()->create([
                'event_id' => $festival->id, 'name' => $name, 'genre' => $genre, 'country' => $country,
                'bio' => ['nl' => "{$name} brengt {$genre} met veel energie naar Zomerklanken.", 'en' => "{$name} brings energetic {$genre} to Zomerklanken."],
            ]);
        }

        // Three festival days, three stages, each act about an hour.
        $slot = 0;
        foreach (['2027-07-09', '2027-07-10', '2027-07-11'] as $day) {
            foreach ($stages as $s => $stage) {
                foreach (['16:00', '18:30', '21:00'] as $time) {
                    $artist = $artists[$slot++ % count($artists)];
                    $start = $this->date("{$day} {$time}");
                    Performance::query()->create([
                        'event_id' => $festival->id, 'artist_id' => $artist->id, 'stage_id' => $stage->id,
                        'starts_at' => $start->copy()->addMinutes($s * 15), 'ends_at' => $start->copy()->addMinutes($s * 15 + 75),
                    ]);
                }
            }
        }

        foreach ([
            [['nl' => 'Mag ik eten en drinken meenemen?', 'en' => 'Can I bring food and drinks?', 'fr' => 'Puis-je apporter à manger et à boire ?'],
                ['nl' => 'Een lege drinkbus mag; water tap je gratis aan de waterpunten. Eten en drank van buiten zijn niet toegelaten.', 'en' => 'An empty bottle is fine; water is free at the water points. Outside food and drinks are not allowed.', 'fr' => 'Une gourde vide est autorisée ; l’eau est gratuite aux points d’eau.']],
            [['nl' => 'Hoe betaal ik op het festival?', 'en' => 'How do I pay at the festival?', 'fr' => 'Comment payer au festival ?'],
                ['nl' => 'Enkel cashless: laad je wallet op in deze app of aan een oplaadpunt en toon je QR-code aan de bar.', 'en' => 'Cashless only: top up your wallet in this app or at a top-up point and show your QR code at the bar.', 'fr' => 'Uniquement sans espèces : rechargez votre wallet dans l’app et montrez votre QR code au bar.']],
            [['nl' => 'Krijg ik mijn resterend saldo terug?', 'en' => 'Can I get my remaining balance back?', 'fr' => 'Puis-je récupérer mon solde ?'],
                ['nl' => 'Ja, tot 14 dagen na het festival vraag je de terugbetaling aan in de app.', 'en' => 'Yes, request a refund in the app up to 14 days after the festival.', 'fr' => 'Oui, jusqu’à 14 jours après le festival via l’app.']],
            [['nl' => 'Is er een vestiaire?', 'en' => 'Is there a cloakroom?', 'fr' => 'Y a-t-il un vestiaire ?'],
                ['nl' => 'Ja, aan de hoofdingang (€ 3 per stuk).', 'en' => 'Yes, at the main entrance (€3 per item).', 'fr' => 'Oui, à l’entrée principale (3 € par article).']],
        ] as $i => [$question, $answer]) {
            FaqItem::query()->create(['event_id' => $festival->id, 'question' => $question, 'answer' => $answer, 'sort_order' => ($i + 1) * 10]);
        }

        foreach ([
            ['getting_there', ['nl' => 'Bereikbaarheid', 'en' => 'Getting there', 'fr' => 'Accès'],
                ['nl' => "Met de trein: station Gent-Sint-Pieters ligt op 10 minuten wandelen.\nMet de fiets: gratis bewaakte fietsenstalling aan de Charles de Kerchovelaan.\nMet de auto: parkeer aan P+R Gentbrugge en neem tram 1.", 'en' => "By train: Gent-Sint-Pieters station is a 10-minute walk.\nBy bike: free guarded bike parking at Charles de Kerchovelaan.\nBy car: park at P+R Gentbrugge and take tram 1."]],
            ['opening_hours', ['nl' => 'Openingsuren', 'en' => 'Opening hours', 'fr' => 'Horaires'],
                ['nl' => "Vrijdag: 14:00 – 01:00\nZaterdag: 13:00 – 01:00\nZondag: 13:00 – 23:59", 'en' => "Friday: 14:00 – 01:00\nSaturday: 13:00 – 01:00\nSunday: 13:00 – 23:59"]],
            ['accessibility', ['nl' => 'Toegankelijkheid', 'en' => 'Accessibility', 'fr' => 'Accessibilité'],
                ['nl' => "Verhard pad naar alle podia, een verhoogd platform aan het hoofdpodium en aangepaste toiletten.\nBegeleiders van bezoekers met een beperking hebben gratis toegang.", 'en' => "Paved paths to all stages, a raised platform at the main stage and accessible toilets.\nCompanions of visitors with a disability get in for free."]],
            ['safety', ['nl' => 'Veiligheid & EHBO', 'en' => 'Safety & first aid', 'fr' => 'Sécurité & premiers secours'],
                ['nl' => 'De EHBO-post staat naast de Bostent. Bij nood: bel het noodnummer onder Contact of spreek een steward aan.', 'en' => 'First aid is next to the Forest tent. In an emergency, call the emergency number under Contact or ask a steward.']],
        ] as $i => [$category, $title, $body]) {
            InfoPage::query()->create(['event_id' => $festival->id, 'category' => $category, 'title' => $title, 'body' => $body, 'sort_order' => ($i + 1) * 10]);
        }

        NewsPost::query()->create([
            'event_id' => $festival->id, 'pinned' => true, 'published_at' => now()->subDay(), 'created_by_user_id' => $admin->id,
            'title' => ['nl' => 'Timetable is online!', 'en' => 'The timetable is online!', 'fr' => 'L’horaire est en ligne !'],
            'body' => ['nl' => 'Bekijk het volledige programma en markeer je favorieten: we sturen je een melding als er iets wijzigt.', 'en' => 'Check the full programme and mark your favourites: we notify you when something changes.'],
        ]);
        NewsPost::query()->create([
            'event_id' => $festival->id, 'published_at' => now()->subHours(3), 'created_by_user_id' => $admin->id,
            'title' => ['nl' => 'Nieuw: herbruikbare bekers', 'en' => 'New: reusable cups'],
            'body' => ['nl' => 'Dit jaar drink je uit herbruikbare bekers. Je betaalt € 1 waarborg en krijgt die terug aan elke bar.', 'en' => 'This year you drink from reusable cups: €1 deposit, refunded at every bar.'],
        ]);
        EventExperience::bump($festival);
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
