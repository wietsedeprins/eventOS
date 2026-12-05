<?php

namespace Tests\Concurrency;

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
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\RecordPosTopup;
use EventOS\Modules\Wallet\Actions\SelectEventWallet;
use EventOS\Modules\Wallet\Models\Purchase;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * Financial rules under real parallel load (separate processes, real row locks):
 * simultaneous payments, the same webhook at once, the same payment request at once.
 */
class ConcurrentPaymentsTest extends ConcurrencyTestCase
{
    private Organization $org;

    private Event $event;

    private Wallet $wallet;

    private string $posToken;

    private Visitor $visitor;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantContext::class);
        $this->org = Organization::factory()->create();
        $admin = User::factory()->create();
        $tenant->runAs($this->org, function () use ($admin): void {
            Membership::query()->create(['user_id' => $admin->id, 'role_id' => Role::findByKey(SystemRoles::ORGANIZATION_ADMIN)->id, 'status' => MembershipStatus::Active, 'joined_at' => now()]);
            $this->event = Event::factory()->status(EventStatus::Live)->create(['currency' => 'EUR']);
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

    private function purchaseRequest(int $amount, string $key): array
    {
        return [
            'method' => 'POST',
            'uri' => self::API.'/organizations/'.$this->org->uuid.'/events/'.$this->event->uuid.'/purchases',
            'headers' => ['Authorization' => 'Bearer '.$this->posToken, 'Idempotency-Key' => $key],
            'body' => ['wallet' => $this->wallet->uuid, 'lines' => [['description' => 'Pils', 'quantity' => 1, 'unit_price' => $amount, 'vat_rate' => '21']]],
        ];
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
        $this->assertSame(3, Purchase::acrossTenants()->where('wallet_id', $this->wallet->id)->count());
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
        $this->assertSame(1, Purchase::acrossTenants()->where('idempotency_key', $key)->count());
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
        $sold = Purchase::acrossTenants()->where('wallet_id', $this->wallet->id)->count();
        $this->assertGreaterThanOrEqual(4, $sold); // 10,00 before the top-up lands
        $this->assertSame(2000 - $sold * 250, $this->available());
        $this->assertGreaterThanOrEqual(0, $this->available());
        $this->assertReconciled();
    }
}
