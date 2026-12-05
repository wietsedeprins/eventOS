<?php

namespace Tests\Concerns;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Finance\FinanceReport;
use EventOS\Modules\Payments\Finance\Reconciler;
use EventOS\Modules\Payments\Models\FinancialReconciliation;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Payments\Providers\SandboxPaymentProvider;
use EventOS\Modules\Pos\Enums\PointOfSaleType;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\Models\TerminalAssignment;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/** A live event with a visitor wallet, online top-ups through the sandbox provider, organizer calls. */
trait InteractsWithPayments
{
    use InteractsWithVisitors;

    protected Organization $org;

    protected Event $liveEvent;

    protected string $visitorToken;

    protected Wallet $wallet;

    /** @var array<int, Terminal> default terminal per event id */
    private array $terminals = [];

    protected function setUpCashless(): void
    {
        $this->org = $this->organization();
        $this->liveEvent = $this->event($this->org, ['currency' => 'EUR'], EventStatus::Live);
        $this->visitorToken = $this->visitorSession()['auth']['access_token'];
        $uuid = $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/events/'.$this->liveEvent->uuid.'/wallet')->assertCreated()->json('data.id');
        $this->wallet = Wallet::acrossTenants()->where('uuid', $uuid)->firstOrFail();
    }

    protected function sandbox(): SandboxPaymentProvider
    {
        /** @var SandboxPaymentProvider $provider */
        $provider = app(PaymentProviderManager::class)->provider('sandbox');

        return $provider;
    }

    protected static function key(): array
    {
        return ['Idempotency-Key' => 'k-'.Str::random(30)];
    }

    /** Visitor starts an online top-up; returns the response data (topup + payment). */
    protected function startTopup(int $amount, ?array $key = null): array
    {
        return $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/topups', ['amount' => $amount], $key ?? self::key())
            ->assertSuccessful()->json('data');
    }

    protected function reference(array $topup): string
    {
        return Str::afterLast($topup['payment']['checkout_url'], '/');
    }

    /** @param  array{payload: string, headers: array<string, string>}  $webhook */
    protected function deliver(array $webhook, string $provider = 'sandbox'): TestResponse
    {
        $this->app->forgetScopedInstances();
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($webhook['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', self::API.'/webhooks/payments/'.$provider, [], [], [], $server, $webhook['payload']);
    }

    /** Full online top-up: start, pay at the sandbox, webhook. */
    protected function topUpOnline(int $amount): array
    {
        $topup = $this->startTopup($amount);
        $this->deliver($this->sandbox()->simulate($this->reference($topup), PaymentIntentStatus::Succeeded))->assertOk();

        return $topup;
    }

    protected function asUser(User $user, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        Sanctum::actingAs($user);

        return $this->json($method, $uri, $data, $headers);
    }

    protected function eventUrl(string $path = '', ?Event $event = null): string
    {
        $event ??= $this->liveEvent;
        $org = Organization::query()->findOrFail($event->organization_id);

        return $this->orgUrl($org, 'events/'.$event->uuid.($path !== '' ? '/'.ltrim($path, '/') : ''));
    }

    protected function available(?Wallet $wallet = null): int
    {
        return (int) WalletAccount::acrossTenants()->where('wallet_id', ($wallet ?? $this->wallet)->id)->where('type', WalletAccount::AVAILABLE)->value('balance');
    }

    protected function reserved(?Wallet $wallet = null): int
    {
        return (int) WalletAccount::acrossTenants()->where('wallet_id', ($wallet ?? $this->wallet)->id)->where('type', WalletAccount::OFFLINE_RESERVED)->value('balance');
    }

    protected function entries(?string $type = null): int
    {
        return JournalEntry::acrossTenants()->when($type, fn ($q) => $q->where('type', $type))->count();
    }

    /** @return array<string, int> balance per account code of the live event (normal side positive) */
    protected function balances(): array
    {
        return $this->tenant()->runAs($this->org, fn () => app(FinanceReport::class)->accountBalances($this->liveEvent));
    }

    protected function reconcile(): FinancialReconciliation
    {
        $this->app->forgetScopedInstances();

        return $this->tenant()->runAs($this->org, fn () => app(Reconciler::class)->run());
    }

    /** A cart item for one product of the given price (created and linked to the bar on the fly). */
    protected function sale(int $amount, string $rate = '21'): array
    {
        return $this->line($amount, 1, $rate);
    }

    /** @return array{product: string, quantity: int} */
    protected function line(int $price, int $quantity = 1, string $rate = '21', int $deposit = 0, ?string $name = null, ?Event $event = null): array
    {
        return ['product' => $this->product($price, $rate, $deposit, $name, $event)->uuid, 'quantity' => $quantity];
    }

    /** The default point of sale ("Bar") with one terminal, per event. */
    protected function terminal(?Event $event = null): Terminal
    {
        $event ??= $this->liveEvent;

        return $this->terminals[$event->id] ??= $this->inOrg($event, function () use ($event): Terminal {
            $pos = PointOfSale::query()->create(['event_id' => $event->id, 'name' => 'Bar', 'type' => PointOfSaleType::Bar]);

            return Terminal::query()->create(['event_id' => $event->id, 'point_of_sale_id' => $pos->id, 'name' => 'Terminal 1']);
        });
    }

    /** A product with a default price, sold at the given (default) terminal's point of sale. */
    protected function product(int $price, string $rate = '21', int $deposit = 0, ?string $name = null, ?Event $event = null, ?Terminal $terminal = null): Product
    {
        $event ??= $this->liveEvent;
        $terminal ??= $this->terminal($event);

        return $this->inOrg($event, function () use ($event, $terminal, $price, $rate, $deposit, $name): Product {
            $product = Product::query()->create([
                'event_id' => $event->id,
                'name' => $name ?? 'Artikel '.Str::random(8),
                'vat_rate' => $rate,
                'deposit_amount' => $deposit,
            ]);
            ProductPrice::query()->create(['product_id' => $product->id, 'amount' => $price, 'valid_from' => now()]);
            $product->pointsOfSale()->attach($terminal->point_of_sale_id, ['organization_id' => $event->organization_id]);

            return $product;
        });
    }

    protected function assignToTerminal(User $user, ?Terminal $terminal = null, bool $wholePointOfSale = false): TerminalAssignment
    {
        $terminal ??= $this->terminal();

        return $this->tenant()->runAs(Organization::query()->findOrFail($terminal->organization_id), fn () => TerminalAssignment::query()->create([
            'event_id' => $terminal->event_id,
            'point_of_sale_id' => $terminal->point_of_sale_id,
            'terminal_id' => $wholePointOfSale ? null : $terminal->id,
            'user_id' => $user->id,
        ]));
    }

    protected function salesUrl(?Terminal $terminal = null, ?Event $event = null): string
    {
        $event ??= $this->liveEvent;

        return $this->eventUrl('pos/terminals/'.($terminal ?? $this->terminal($event))->uuid.'/sales', $event);
    }

    /** Check out a cart on the default terminal as an organization admin; returns the sale uuid. */
    protected function buy(array $items, ?User $cashier = null): string
    {
        return $this->asUser($cashier ?? $this->member($this->org), 'POST', $this->salesUrl(), ['wallet' => $this->wallet->uuid, 'items' => $items], self::key())
            ->assertCreated()->json('data.id');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inOrg(Event $event, callable $callback): mixed
    {
        return $this->tenant()->runAs(Organization::query()->findOrFail($event->organization_id), $callback);
    }
}
