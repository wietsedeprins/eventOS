<?php

namespace Tests\Concurrency;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Database\Factories\VisitorFactory;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Payments\Actions\StartTopupPayment;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Finance\Reconciler;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Payments\Providers\SandboxPaymentProvider;
use EventOS\Modules\Pos\Enums\PointOfSaleType;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\SaleItem;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\RecordPosTopup;
use EventOS\Modules\Wallet\Actions\SelectEventWallet;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Financial rules under real parallel load (separate processes, real row locks):
 * simultaneous sales (one wallet, several terminals), the same webhook at once, the same
 * payment request at once, a price change in the middle of a rush.
 */
class ConcurrentPaymentsTest extends ConcurrencyTestCase
{
    private Organization $org;

    private Event $event;

    private Wallet $wallet;

    private string $posToken;

    private Visitor $visitor;

    /** @var list<Terminal> two terminals of one bar */
    private array $terminals = [];

    /** @var array<int, Product> product per price */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantContext::class);
        $this->org = Organization::factory()->create();
        $admin = User::factory()->create();
        $tenant->runAs($this->org, function () use ($admin): void {
            Membership::query()->create(['user_id' => $admin->id, 'role_id' => Role::findByKey(SystemRoles::ORGANIZATION_ADMIN)->id, 'status' => MembershipStatus::Active, 'joined_at' => now()]);
            $this->event = Event::factory()->status(EventStatus::Live)->create(['currency' => 'EUR']);
            $bar = PointOfSale::query()->create(['event_id' => $this->event->id, 'name' => 'Bar', 'type' => PointOfSaleType::Bar]);
            foreach ([1, 2] as $n) {
                $this->terminals[] = Terminal::query()->create(['event_id' => $this->event->id, 'point_of_sale_id' => $bar->id, 'name' => 'Terminal '.$n]);
            }
            foreach ([100, 250, 300, 400] as $price) {
                $product = Product::query()->create(['event_id' => $this->event->id, 'name' => 'Product '.$price, 'vat_rate' => '21']);
                ProductPrice::query()->create(['product_id' => $product->id, 'amount' => $price, 'valid_from' => now()->subMinute()]);
                $product->pointsOfSale()->attach($bar->id, ['organization_id' => $this->org->id]);
                $this->products[$price] = $product;
            }
        });
        $this->posToken = $admin->createToken('pos')->plainTextToken;

        $this->visitor = Visitor::factory()->create();
        $this->wallet = app(SelectEventWallet::class)($this->visitor, $this->event)['wallet'];
        $tenant->clear();

        $tenant->runAs($this->org, fn () => app(RecordPosTopup::class)($this->wallet, 1000, 'pos_cash', 'setup-'.Str::random(20), $admin));
    }

    private function inTenant(callable $fn): mixed
    {
        return app(TenantContext::class)->runAs($this->org, $fn);
    }

    private function available(): int
    {
        return (int) WalletAccount::acrossTenants()->where('wallet_id', $this->wallet->id)->where('type', WalletAccount::AVAILABLE)->value('balance');
    }

    /** A checkout of one product of the given (initial) price on terminal 0 or 1. */
    private function purchaseRequest(int $amount, string $key, int $terminal = 0, ?int $expectedTotal = null): array
    {
        return [
            'method' => 'POST',
            'uri' => $this->eventUri('pos/terminals/'.$this->terminals[$terminal]->uuid.'/sales'),
            'headers' => ['Authorization' => 'Bearer '.$this->posToken, 'Idempotency-Key' => $key],
            'body' => ['wallet' => $this->wallet->uuid, 'items' => [['product' => $this->products[$amount]->uuid, 'quantity' => 1]]]
                + ($expectedTotal !== null ? ['expected_total' => $expectedTotal] : []),
        ];
    }

    private function eventUri(string $path): string
    {
        return self::API.'/organizations/'.$this->org->uuid.'/events/'.$this->event->uuid.'/'.$path;
    }

    private function assertReconciled(): void
    {
        $run = $this->inTenant(fn () => app(Reconciler::class)->run());
        $this->assertSame(0, $run->discrepancy_count, json_encode($run->discrepancies));
    }

    public function test_simultaneous_payments_never_spend_more_than_the_balance(): void
    {
        // 8 purchases of 3,00 at the same moment on a wallet of 10,00: exactly 3 can succeed.
        $results = $this->concurrently(array_map(fn ($i) => $this->purchaseRequest(300, 'parallel-'.$i.'-'.Str::random(16)), range(1, 8)));

        $this->assertSame([201 => 3, 409 => 5], self::statuses($results), json_encode($results));
        foreach ($results as $result) {
            if ($result['status'] === 409) {
                $this->assertSame('insufficient_funds', $result['body']['code']);
            }
        }
        $this->assertSame(100, $this->available());
        $this->assertSame(3, Sale::acrossTenants()->where('wallet_id', $this->wallet->id)->count());
        $this->assertReconciled();
    }

    public function test_the_same_purchase_sent_simultaneously_is_booked_once(): void
    {
        $key = 'same-key-'.Str::random(20);
        $results = $this->concurrently(array_fill(0, 6, $this->purchaseRequest(400, $key)));

        $statuses = self::statuses($results);
        $this->assertSame(1, $statuses[201] ?? 0, json_encode($results));
        $this->assertSame(5, $statuses[200] ?? 0, json_encode($results));
        $this->assertCount(1, array_unique(array_map(fn ($r) => $r['body']['data']['id'], $results)));

        $this->assertSame(600, $this->available());
        $this->assertSame(1, Sale::acrossTenants()->where('idempotency_key', $key)->count());
        $this->assertReconciled();
    }

    public function test_the_same_webhook_delivered_simultaneously_credits_once(): void
    {
        /** @var SandboxPaymentProvider $sandbox */
        $sandbox = app(PaymentProviderManager::class)->provider('sandbox');
        $topup = $this->inTenant(fn () => app(StartTopupPayment::class)($this->visitor, $this->wallet, 2500, 'webhook-'.Str::random(20)));
        $webhook = $sandbox->simulate($topup['intent']->provider_reference, PaymentIntentStatus::Succeeded);

        $results = $this->concurrently(array_fill(0, 6, [
            'method' => 'POST', 'uri' => self::API.'/webhooks/payments/sandbox', 'headers' => $webhook['headers'], 'body' => $webhook['payload'],
        ]));

        $this->assertSame([200 => 6], self::statuses($results), json_encode($results));
        $outcomes = array_count_values(array_map(fn ($r) => $r['body']['result'], $results));
        $this->assertSame(1, $outcomes['payment_applied'] ?? 0, json_encode($outcomes));
        $this->assertSame(5, ($outcomes['duplicate'] ?? 0) + ($outcomes['payment_unchanged'] ?? 0), json_encode($outcomes));

        $this->assertSame(3500, $this->available());
        $this->assertSame(1, JournalEntry::acrossTenants()->where('source_type', 'payment_intent')->where('source_uuid', $topup['intent']->uuid)->count());
        $this->assertReconciled();
    }

    public function test_the_same_payment_request_sent_simultaneously_creates_one_payment(): void
    {
        $token = $this->postJson(self::API.'/visitor/auth/login', [
            'email' => $this->visitor->email, 'password' => VisitorFactory::PASSWORD,
            'device' => ['name' => 'Concurrency', 'platform' => 'android', 'app_version' => '1.0.0'],
        ])->assertOk()->json('auth.access_token');

        $key = 'topup-'.Str::random(24);
        $results = $this->concurrently(array_fill(0, 6, [
            'method' => 'POST',
            'uri' => self::API.'/visitor/wallets/'.$this->wallet->uuid.'/topups',
            'headers' => ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => $key],
            'body' => ['amount' => 2000],
        ]));

        $statuses = self::statuses($results);
        $this->assertSame(1, $statuses[201] ?? 0, json_encode($results));
        $this->assertSame(5, $statuses[200] ?? 0, json_encode($results));
        $this->assertCount(1, array_unique(array_map(fn ($r) => $r['body']['data']['payment']['id'], $results)));
        $this->assertCount(1, array_unique(array_map(fn ($r) => $r['body']['data']['payment']['checkout_url'], $results)), 'One payment at the provider.');

        $intents = PaymentIntent::acrossTenants()->where('wallet_id', $this->wallet->id)->get();
        $this->assertCount(1, $intents);
        $this->assertNotNull($intents[0]->provider_reference);
        $this->assertSame(1000, $this->available());
    }

    public function test_payments_and_top_ups_at_the_same_time_stay_consistent(): void
    {
        /** @var SandboxPaymentProvider $sandbox */
        $sandbox = app(PaymentProviderManager::class)->provider('sandbox');
        $topup = $this->inTenant(fn () => app(StartTopupPayment::class)($this->visitor, $this->wallet, 1000, 'mixed-'.Str::random(20)));
        $webhook = $sandbox->simulate($topup['intent']->provider_reference, PaymentIntentStatus::Succeeded);

        $requests = array_map(fn ($i) => $this->purchaseRequest(250, 'mixed-'.$i.'-'.Str::random(16)), range(1, 6));
        $requests[] = ['method' => 'POST', 'uri' => self::API.'/webhooks/payments/sandbox', 'headers' => $webhook['headers'], 'body' => $webhook['payload']];
        $results = $this->concurrently($requests);

        // No request may fail with a server error (deadlocks are retried, never leaked).
        $this->assertArrayNotHasKey(500, self::statuses($results), json_encode($results));
        $sold = Sale::acrossTenants()->where('wallet_id', $this->wallet->id)->count();
        $this->assertGreaterThanOrEqual(4, $sold); // 10,00 before the top-up lands
        $this->assertSame(2000 - $sold * 250, $this->available());
        $this->assertGreaterThanOrEqual(0, $this->available());
        $this->assertReconciled();
    }

    public function test_concurrent_sales_on_two_terminals_number_receipts_without_gaps(): void
    {
        // 10 sales of 1,00 spread over two terminals on a wallet of exactly 10,00: all succeed.
        $results = $this->concurrently(array_map(fn ($i) => $this->purchaseRequest(100, 'rush-'.$i.'-'.Str::random(16), $i % 2), range(0, 9)));

        $this->assertSame([201 => 10], self::statuses($results), json_encode($results));
        $this->assertSame(0, $this->available());
        foreach ($this->terminals as $terminal) {
            $numbers = Sale::acrossTenants()->where('terminal_id', $terminal->id)->orderBy('number')->pluck('number')->all();
            $this->assertSame([1, 2, 3, 4, 5], $numbers, 'gap-free receipt numbers per terminal');
            $this->assertSame(5, Terminal::acrossTenants()->whereKey($terminal->id)->value('last_sale_number'));
        }
        // Every sale is linked to event, organization, terminal and its own journal entry.
        $sales = Sale::acrossTenants()->where('event_id', $this->event->id)->get();
        $this->assertCount(10, $sales->pluck('journal_entry_id')->unique());
        $this->assertTrue($sales->every(fn (Sale $s) => $s->event_id === $this->event->id && $s->organization_id === $this->org->id && $s->terminal_id !== null));
        $this->assertReconciled();
    }

    public function test_a_price_change_during_a_rush_never_charges_an_unconfirmed_price(): void
    {
        $product = $this->products[300];
        // The terminals show 3,00; meanwhile the manager raises the price to 3,50.
        $requests = array_map(fn ($i) => $this->purchaseRequest(300, 'price-'.$i.'-'.Str::random(16), $i % 2, 300), range(1, 6));
        array_splice($requests, 3, 0, [[
            'method' => 'POST',
            'uri' => $this->eventUri('products/'.$product->uuid.'/prices'),
            'headers' => ['Authorization' => 'Bearer '.$this->posToken],
            'body' => ['amount' => 350],
        ]]);
        $results = $this->concurrently($requests);

        $statuses = self::statuses($results);
        $this->assertArrayNotHasKey(500, $statuses, json_encode($results));
        $sold = $statuses[201] ?? 0;
        $this->assertSame(7, $sold + ($statuses[409] ?? 0), json_encode($results)); // 6 sales + the price change (201)
        foreach ($results as $result) {
            if ($result['status'] === 409) {
                $this->assertSame('price_changed', $result['body']['code']);
                $this->assertSame(350, $result['body']['amount']);
            }
        }

        // Exactly two price periods, back to back; every sold line points at the 3,00 period it was charged.
        $prices = ProductPrice::acrossTenants()->where('product_id', $product->id)->orderBy('id')->get();
        $this->assertSame([300, 350], $prices->pluck('amount')->all());
        $this->assertEquals($prices[0]->valid_until, $prices[1]->valid_from);
        $items = SaleItem::acrossTenants()->where('product_id', $product->id)->get();
        $this->assertCount($sold - 1, $items);
        $this->assertTrue($items->every(fn (SaleItem $i) => $i->unit_price === 300 && $i->product_price_id === $prices[0]->id));
        $this->assertSame(1000 - ($sold - 1) * 300, $this->available());
        $this->assertReconciled();
    }

    public function test_one_idempotency_key_sent_from_two_terminals_at_once_pays_once(): void
    {
        $key = 'dup-'.Str::random(20);
        $results = $this->concurrently([
            $this->purchaseRequest(400, $key, 0), $this->purchaseRequest(400, $key, 1),
            $this->purchaseRequest(400, $key, 0), $this->purchaseRequest(400, $key, 1),
        ]);

        $statuses = self::statuses($results);
        $this->assertSame(1, $statuses[201] ?? 0, json_encode($results));
        // The same request again is a replay (200); the key from the other terminal is refused (422).
        $this->assertSame(3, ($statuses[200] ?? 0) + ($statuses[422] ?? 0), json_encode($results));
        $this->assertSame(1, Sale::acrossTenants()->where('idempotency_key', $key)->count());
        $this->assertSame(600, $this->available());
        $this->assertReconciled();
    }

    public function test_simultaneous_sales_on_different_wallets_and_terminals_never_deadlock(): void
    {
        // Found by the Sprint 11 load test: sales of one organization on different wallets and
        // terminals only meet at the ledger chain head; they must queue there, not deadlock.
        $admin = User::query()->whereKey(PersonalAccessToken::findToken($this->posToken)->tokenable_id)->sole();
        $requests = [];
        foreach (range(0, 11) as $i) {
            $visitor = Visitor::factory()->create();
            $wallet = app(SelectEventWallet::class)($visitor, $this->event)['wallet'];
            app(TenantContext::class)->clear();
            $terminal = $this->inTenant(function () use ($wallet, $admin, $i): Terminal {
                app(RecordPosTopup::class)($wallet, 1000, 'pos_cash', 'setup-'.Str::random(20), $admin);

                return Terminal::query()->create(['event_id' => $this->event->id, 'point_of_sale_id' => $this->terminals[0]->point_of_sale_id, 'name' => 'Extra '.$i]);
            });
            $requests[] = [
                'method' => 'POST',
                'uri' => $this->eventUri('pos/terminals/'.$terminal->uuid.'/sales'),
                'headers' => ['Authorization' => 'Bearer '.$this->posToken, 'Idempotency-Key' => 'spread-'.$i.'-'.Str::random(16)],
                'body' => ['wallet' => $wallet->uuid, 'items' => [['product' => $this->products[250]->uuid, 'quantity' => 1]]],
            ];
        }

        $results = $this->concurrently($requests);

        $this->assertSame([201 => 12], self::statuses($results), json_encode($results));
        $this->assertReconciled();
    }
}
