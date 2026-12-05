<?php

namespace Tests\Feature\Payments;

use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\PaymentWebhook;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\WalletLedgerLine;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithPayments;
use Tests\Support\FlakyPaymentProvider;
use Tests\TestCase;

/** Online top-ups through the (sandbox) payment provider: webhooks, idempotency, failures. */
class OnlineTopupTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    public function test_a_confirmed_payment_credits_the_wallet_once_through_the_ledger(): void
    {
        $topup = $this->startTopup(2500);
        $this->assertSame(0, $this->available(), 'Nothing is credited before the provider confirms.');
        $this->assertSame(0, $this->entries());

        $this->deliver($this->sandbox()->simulate($this->reference($topup), PaymentIntentStatus::Succeeded))
            ->assertOk()->assertJsonPath('result', 'payment_applied');

        $this->assertSame(2500, $this->available());
        $this->assertSame(1, $this->entries('topup'));
        $this->assertSame(['1100' => 2500, '2100' => 2500], array_intersect_key($this->balances(), ['1100' => 1, '2100' => 1]));

        $intent = PaymentIntent::acrossTenants()->sole();
        $this->assertSame(PaymentIntentStatus::Succeeded, $intent->status);
        $this->assertSame(['brand' => 'visa', 'last4' => '4242'], $intent->payment_method, 'Only brand and last four digits are kept.');
        $this->assertSame('succeeded', Topup::acrossTenants()->sole()->status->value);

        $line = WalletLedgerLine::acrossTenants()->sole();
        $this->assertSame([2500, 2500, 'topup'], [$line->amount, $line->balance_after, $line->entry_type]);

        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/topups/'.$topup['id'])
            ->assertOk()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.payment.checkout_url', null);
        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/transactions')
            ->assertOk()->assertJsonPath('data.0.available_change', 2500)->assertJsonPath('data.0.available_after', 2500);
    }

    public function test_a_duplicate_webhook_is_processed_only_once(): void
    {
        $topup = $this->startTopup(4000);
        $webhook = $this->sandbox()->simulate($this->reference($topup), PaymentIntentStatus::Succeeded);

        $this->deliver($webhook)->assertOk()->assertJsonPath('result', 'payment_applied');
        $this->deliver($webhook)->assertOk()->assertJsonPath('result', 'duplicate');
        $this->deliver($webhook)->assertOk()->assertJsonPath('result', 'duplicate');

        // The provider may also resend the same state under a new event id: still one booking.
        $resent = $this->sandbox()->signedEvent('payment.succeeded', json_decode($webhook['payload'], true)['data']);
        $this->deliver($resent)->assertOk()->assertJsonPath('result', 'payment_unchanged');

        $this->assertSame(4000, $this->available());
        $this->assertSame(1, $this->entries('topup'));
        $this->assertSame(3, PaymentWebhook::query()->where('provider_event_id', json_decode($webhook['payload'], true)['id'])->value('deliveries'));
        $this->assertSame(0, $this->reconcile()->discrepancy_count);
    }

    public function test_the_same_payment_request_twice_creates_one_payment(): void
    {
        $key = self::key();
        $first = $this->startTopup(1500, $key);
        $second = $this->startTopup(1500, $key);

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame($first['payment']['id'], $second['payment']['id']);
        $this->assertSame($first['payment']['checkout_url'], $second['payment']['checkout_url']);
        $this->assertSame(1, PaymentIntent::acrossTenants()->count());
        $this->assertSame(1, Topup::acrossTenants()->count());

        // A different key is a new, separate payment request.
        $this->startTopup(1500);
        $this->assertSame(2, PaymentIntent::acrossTenants()->count());
    }

    public function test_webhooks_with_an_invalid_signature_are_rejected_and_book_nothing(): void
    {
        $topup = $this->startTopup(2000);
        $valid = $this->sandbox()->simulate($this->reference($topup), PaymentIntentStatus::Succeeded);

        $tampered = $valid;
        $tampered['payload'] = str_replace('"amount":2000', '"amount":200000', $valid['payload']);
        $this->deliver($tampered)->assertStatus(400)->assertJsonPath('result', 'invalid_signature');

        $this->deliver(['payload' => $valid['payload'], 'headers' => []])->assertStatus(400);
        $this->deliver(['payload' => $valid['payload'], 'headers' => ['sandbox-signature' => 't='.now()->timestamp.',v1='.str_repeat('a', 64)]])->assertStatus(400);

        // Replay of a correctly signed but old delivery (outside the tolerance window).
        $old = $this->sandbox()->signedEvent('payment.succeeded', ['reference' => $this->reference($topup), 'status' => 'succeeded', 'amount' => 2000, 'currency' => 'EUR'], null, now()->subMinutes(10)->timestamp);
        $this->deliver($old)->assertStatus(400);

        $this->deliver($valid, 'unknown')->assertNotFound();

        $this->assertSame(0, $this->available());
        $this->assertSame(0, $this->entries());
        $this->assertSame(4, PaymentWebhook::query()->where('status', 'rejected')->where('signature_valid', false)->count());
        $this->assertNull(PaymentWebhook::query()->where('status', 'rejected')->value('payload'), 'Unverified content is not stored.');
    }

    public function test_a_failed_top_up_books_nothing_and_a_late_success_is_flagged_for_review(): void
    {
        $topup = $this->startTopup(3000);
        $reference = $this->reference($topup);

        $this->deliver($this->sandbox()->simulate($reference, PaymentIntentStatus::Failed))->assertOk();

        $this->assertSame(0, $this->available());
        $this->assertSame(0, $this->entries());
        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/topups/'.$topup['id'])
            ->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure_reason', 'card_declined');

        // The provider later claims the payment succeeded after all: never booked silently.
        $late = $this->sandbox()->signedEvent('payment.succeeded', ['reference' => $reference, 'status' => 'succeeded', 'amount' => 3000, 'currency' => 'EUR']);
        $this->deliver($late)->assertOk()->assertJsonPath('result', 'payment_review');

        $this->assertSame(0, $this->available());
        $this->assertSame(0, $this->entries());
        $intent = PaymentIntent::acrossTenants()->sole();
        $this->assertSame(PaymentIntentStatus::Failed, $intent->status);
        $this->assertTrue($intent->requires_review);

        $run = $this->reconcile();
        $this->assertSame('discrepancies', $run->status);
        $this->assertSame(['payments_review'], array_column($run->discrepancies, 'check'));
    }

    public function test_cancelled_and_mismatching_payments_are_not_credited(): void
    {
        $cancelled = $this->startTopup(1000);
        $this->deliver($this->sandbox()->simulate($this->reference($cancelled), PaymentIntentStatus::Cancelled))->assertOk();
        $this->assertSame('cancelled', Topup::acrossTenants()->where('uuid', $cancelled['id'])->value('status')->value);

        // Signed by the provider but for another amount than we asked: review, no booking.
        $other = $this->startTopup(1000);
        $mismatch = $this->sandbox()->signedEvent('payment.succeeded', ['reference' => $this->reference($other), 'status' => 'succeeded', 'amount' => 100000, 'currency' => 'EUR']);
        $this->deliver($mismatch)->assertOk()->assertJsonPath('result', 'payment_review');

        $this->assertSame(0, $this->available());
        $this->assertSame(0, $this->entries());
        $this->assertTrue(PaymentIntent::acrossTenants()->where('uuid', $other['payment']['id'])->value('requires_review'));
    }

    public function test_polling_applies_the_result_when_the_webhook_is_late(): void
    {
        $topup = $this->startTopup(1800);
        $webhook = $this->sandbox()->simulate($this->reference($topup), PaymentIntentStatus::Succeeded); // not delivered yet

        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/topups/'.$topup['id'])
            ->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->assertSame(1800, $this->available());

        $this->deliver($webhook)->assertOk()->assertJsonPath('result', 'payment_unchanged');
        $this->assertSame(1, $this->entries('topup'));
        $this->assertSame(1800, $this->available());
    }

    public function test_card_data_is_never_stored(): void
    {
        $topup = $this->startTopup(1200);
        $webhook = $this->sandbox()->signedEvent('payment.succeeded', [
            'reference' => $this->reference($topup), 'status' => 'succeeded', 'amount' => 1200, 'currency' => 'EUR',
            'payment_method' => ['brand' => 'mastercard', 'last4' => '4444', 'number' => '5555555555554444', 'cvc' => '123', 'exp_month' => 12],
            'note' => 'card 4111 1111 1111 1111 used',
        ]);
        $this->deliver($webhook)->assertOk();

        $stored = json_encode(PaymentWebhook::query()->whereNotNull('provider_event_id')->sole()->payload);
        $this->assertStringNotContainsString('5555555555554444', $stored);
        $this->assertStringNotContainsString('4111 1111 1111 1111', $stored);
        $this->assertStringNotContainsString('cvc', $stored);
        $this->assertStringNotContainsString('exp_month', $stored);
        $this->assertSame(['brand' => 'mastercard', 'last4' => '4444'], PaymentIntent::acrossTenants()->sole()->payment_method);

        $dump = json_encode(DB::table('payment_intents')->get()).json_encode(DB::table('payment_webhooks')->get()).json_encode(DB::table('audit_logs')->get());
        $this->assertStringNotContainsString('5555555555554444', $dump);
    }

    public function test_the_sandbox_checkout_page_completes_a_payment(): void
    {
        $topup = $this->startTopup(2200);
        $url = parse_url($topup['payment']['checkout_url'], PHP_URL_PATH);

        $this->get($url)->assertOk()->assertSee('22,00')->assertSee('geen kaartgegevens');
        $this->post($url, ['outcome' => 'succeeded'])->assertRedirect();

        $this->assertSame(2200, $this->available());
        $this->get($url)->assertOk()->assertSee('succeeded')->assertDontSee('Betalen</button>', false);
    }

    public function test_an_unreachable_provider_leaves_no_half_payment(): void
    {
        $flaky = new FlakyPaymentProvider($this->sandbox(), ['createPayment']);
        app(PaymentProviderManager::class)->extend('sandbox', $flaky);

        $key = self::key();
        $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/topups', ['amount' => 1000], $key)
            ->assertStatus(503)->assertJsonPath('code', 'payment_provider_unavailable');
        $this->assertSame(PaymentIntentStatus::Created, PaymentIntent::acrossTenants()->sole()->status);
        $this->assertSame(0, $this->entries());

        // Retrying with the same key once the provider is back registers the same intent.
        $flaky->failing = [];
        $retry = $this->startTopup(1000, $key);
        $this->assertSame('pending', $retry['payment']['status']);
        $this->assertSame(1, PaymentIntent::acrossTenants()->count());
    }
}
