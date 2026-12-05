<?php

namespace Tests\Feature\Visitor;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Qr\QrCode;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithVisitors;
use Tests\TestCase;

class WalletTest extends TestCase
{
    use InteractsWithVisitors;

    private function openWallet(string $token, Event $event): array
    {
        return $this->asVisitor($token, 'POST', self::API.'/visitor/events/'.$event->uuid.'/wallet')->assertCreated()->json('data');
    }

    private function book(Organization $org, Event $event, Wallet $wallet, int $topup, int $spend = 0): void
    {
        $this->tenant()->runAs($org, function () use ($event, $wallet, $topup, $spend): void {
            $ledger = app(LedgerService::class);
            $ledger->post((new JournalEntryDraft($event, 'topup', 'test', (string) Str::uuid7(), 'Opwaardering'))
                ->debit(AccountCode::PspClearing, $topup)->credit(AccountCode::WalletCredit, $topup, $wallet));
            if ($spend > 0) {
                $ledger->post((new JournalEntryDraft($event, 'sale', 'test', (string) Str::uuid7(), 'Bar'))
                    ->debit(AccountCode::WalletCredit, $spend, $wallet)->credit(AccountCode::Revenue, $spend));
            }
        });
    }

    public function test_selecting_an_event_opens_one_wallet_and_records_consent(): void
    {
        $org = $this->organization();
        $event = $this->event($org, ['currency' => 'EUR'], EventStatus::Published);
        $session = $this->visitorSession();
        $token = $session['auth']['access_token'];

        $wallet = $this->openWallet($token, $event);
        $this->assertSame(['available' => 0, 'reserved_offline' => 0], array_intersect_key($wallet['balance'], ['available' => 1, 'reserved_offline' => 1]));
        $this->assertSame($event->uuid, $wallet['event']['id']);

        // Idempotent: selecting again returns the same wallet.
        $this->asVisitor($token, 'POST', self::API.'/visitor/events/'.$event->uuid.'/wallet')->assertOk()->assertJsonPath('data.id', $wallet['id']);

        $this->assertSame(1, Wallet::acrossTenants()->count());
        $this->assertDatabaseHas('wallets', ['organization_id' => $org->id, 'visitor_id' => $session['visitor']->id]);
        $this->assertDatabaseHas('visitor_tenant_consents', ['organization_id' => $org->id, 'visitor_id' => $session['visitor']->id]);
    }

    public function test_draft_or_unknown_events_cannot_be_selected(): void
    {
        $draft = $this->event($this->organization(), [], EventStatus::Draft);
        $token = $this->visitorSession()['auth']['access_token'];

        $this->asVisitor($token, 'POST', self::API.'/visitor/events/'.$draft->uuid.'/wallet')->assertNotFound();
        $this->asVisitor($token, 'POST', self::API.'/visitor/events/'.Str::uuid7().'/wallet')->assertNotFound();
        $this->assertSame(0, Wallet::acrossTenants()->count());
    }

    public function test_balance_snapshot_and_history_come_from_the_ledger(): void
    {
        $org = $this->organization();
        $event = $this->event($org, [], EventStatus::Live);
        $token = $this->visitorSession()['auth']['access_token'];
        $data = $this->openWallet($token, $event);
        $wallet = Wallet::acrossTenants()->where('uuid', $data['id'])->sole();

        $this->book($org, $event, $wallet, 5000, 1200);

        $response = $this->asVisitor($token, 'GET', self::API.'/visitor/wallets/'.$wallet->uuid)->assertOk()
            ->assertJsonPath('data.balance.available', 3800)
            ->assertJsonPath('data.balance.reserved_offline', 0);

        // The snapshot is signed with the published Ed25519 key, and tampering breaks it.
        $snapshot = $response->json('data.snapshot');
        $key = QrCode::base64urlDecode($this->getJson(self::API.'/public/keys')->json('data.0.public_key'));
        $signature = QrCode::base64urlDecode($snapshot['signature']);
        $this->assertTrue(sodium_crypto_sign_verify_detached($signature, $snapshot['data'], $key));
        $this->assertSame(3800, json_decode($snapshot['data'], true)['available']);
        $this->assertFalse(sodium_crypto_sign_verify_detached($signature, str_replace('3800', '9800', $snapshot['data']), $key));

        $this->asVisitor($token, 'GET', self::API.'/visitor/wallets/'.$wallet->uuid.'/transactions')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'sale')->assertJsonPath('data.0.available_change', -1200)
            ->assertJsonPath('data.1.type', 'topup')->assertJsonPath('data.1.available_change', 5000);

        $this->asVisitor($token, 'GET', self::API.'/visitor/wallets/'.$wallet->uuid.'/transactions?limit=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.next_before', fn ($v) => is_string($v));
    }

    public function test_a_visitor_never_sees_or_changes_the_wallet_of_another_visitor(): void
    {
        $org = $this->organization();
        $event = $this->event($org, [], EventStatus::Published);
        $victim = $this->visitorSession()['auth']['access_token'];
        $attacker = $this->visitorSession()['auth']['access_token'];
        $wallet = $this->openWallet($victim, $event)['id'];

        $this->asVisitor($attacker, 'GET', self::API.'/visitor/wallets')->assertOk()->assertJsonCount(0, 'data');
        foreach (['', '/transactions', '/qr'] as $suffix) {
            $this->asVisitor($attacker, 'GET', self::API.'/visitor/wallets/'.$wallet.$suffix)->assertNotFound();
        }
        $this->asVisitor($attacker, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr')->assertNotFound();
        $this->asVisitor($attacker, 'POST', self::API.'/visitor/wallets/'.$wallet.'/qr/block', ['reason' => 'lost'])->assertNotFound();
        $this->asVisitor($attacker, 'POST', self::API.'/visitor/wallets/'.$wallet.'/topups', ['amount' => 1000], ['Idempotency-Key' => Str::random(20)])->assertNotFound();

        $this->assertSame(0, Topup::acrossTenants()->count());
    }

    public function test_wallets_at_several_organizations_stay_separate_and_organizers_only_see_their_own(): void
    {
        $orgA = $this->organization();
        $orgB = $this->organization();
        $eventA = $this->event($orgA, [], EventStatus::Published);
        $eventB = $this->event($orgB, [], EventStatus::Published);
        $token = $this->visitorSession()['auth']['access_token'];

        $walletA = $this->openWallet($token, $eventA);
        $this->openWallet($token, $eventB);

        $this->asVisitor($token, 'GET', self::API.'/visitor/wallets')->assertOk()->assertJsonCount(2, 'data');

        $this->tenant()->runAs($orgA, function () use ($walletA): void {
            $this->assertSame([$walletA['id']], Wallet::query()->pluck('uuid')->all());
        });
        $this->tenant()->runAs($orgB, fn () => $this->assertSame(1, Wallet::query()->count()));
        $this->assertDatabaseCount('visitor_tenant_consents', 2);
    }

    public function test_a_topup_starts_one_payment_idempotently_without_touching_the_balance(): void
    {
        $event = $this->event($this->organization(), [], EventStatus::Published);
        $token = $this->visitorSession()['auth']['access_token'];
        $wallet = $this->openWallet($token, $event)['id'];
        $key = ['Idempotency-Key' => 'app-'.Str::random(24)];
        $url = self::API.'/visitor/wallets/'.$wallet.'/topups';

        $first = $this->asVisitor($token, 'POST', $url, ['amount' => 2500], $key)->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.amount', 2500)
            ->assertJsonPath('data.payment.provider', 'sandbox')->assertJsonPath('data.payment.status', 'pending')->json();
        $this->assertStringContainsString('/sandbox/checkout/sbx_pay_', $first['data']['payment']['checkout_url']);
        $this->asVisitor($token, 'POST', $url, ['amount' => 2500], $key)->assertOk()->assertJsonPath('data.id', $first['data']['id'])
            ->assertJsonPath('data.payment.id', $first['data']['payment']['id'])
            ->assertJsonPath('data.payment.checkout_url', $first['data']['payment']['checkout_url']);
        $this->assertDatabaseCount('payment_intents', 1);
        $this->asVisitor($token, 'POST', $url, ['amount' => 9000], $key)->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');

        $this->asVisitor($token, 'POST', $url, ['amount' => 2500])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->asVisitor($token, 'POST', $url, ['amount' => 100], ['Idempotency-Key' => Str::random(20)])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->asVisitor($token, 'POST', $url, ['amount' => 1_000_000], ['Idempotency-Key' => Str::random(20)])->assertUnprocessable();

        $this->asVisitor($token, 'GET', self::API.'/visitor/wallets/'.$wallet)->assertJsonPath('data.balance.available', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }
}
