<?php

namespace Tests\Feature\Ledger;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Ledger\AlreadyReversed;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\InsufficientFunds;
use EventOS\Modules\Ledger\JournalEntryDraft;
use EventOS\Modules\Ledger\LedgerService;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Ledger\Models\LedgerAccount;
use EventOS\Modules\Ledger\UnbalancedEntry;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\SelectEventWallet;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Modules\Wallet\Models\WalletLedgerLine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    private Organization $org;

    private Event $event;

    private Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->organization();
        $this->event = $this->event($this->org, [], EventStatus::Live);
        $this->wallet = app(SelectEventWallet::class)(Visitor::factory()->create(), $this->event)['wallet'];
        $this->tenant()->clear();
    }

    private function draft(string $type = 'topup', ?string $source = null): JournalEntryDraft
    {
        return new JournalEntryDraft($this->event, $type, 'test', $source ?? (string) Str::uuid7());
    }

    private function balance(string $type): int
    {
        return (int) WalletAccount::query()->where('wallet_id', $this->wallet->id)->where('type', $type)->value('balance');
    }

    private function inTenant(callable $fn): mixed
    {
        return $this->tenant()->runAs($this->org, $fn);
    }

    public function test_a_balanced_entry_updates_postings_and_the_wallet_projection(): void
    {
        $this->inTenant(function (): void {
            $ledger = app(LedgerService::class);
            $ledger->post($this->draft()->debit(AccountCode::PspClearing, 5000)->credit(AccountCode::WalletCredit, 5000, $this->wallet));
            $ledger->post($this->draft('offline_reservation')->debit(AccountCode::WalletCredit, 1500, $this->wallet)->credit(AccountCode::OfflineReserved, 1500, $this->wallet));

            $this->assertSame(3500, $this->balance(WalletAccount::AVAILABLE));
            $this->assertSame(1500, $this->balance(WalletAccount::OFFLINE_RESERVED));

            // The wallet sub-ledger has one line per wallet posting, with running balances.
            $this->assertSame([[5000, 5000], [-1500, 3500], [1500, 1500]], WalletLedgerLine::query()->orderBy('id')->get()
                ->map(fn ($l) => [$l->amount, $l->balance_after])->all());

            // The projection equals the ledger (source of truth).
            $credit = LedgerAccount::query()->where('wallet_id', $this->wallet->id)->where('code', AccountCode::WalletCredit->value)->sole();
            $this->assertSame(3500, $ledger->accountBalance($credit));
            $this->assertTrue($ledger->verifyChain());
        });
    }

    public function test_unbalanced_or_invalid_entries_are_refused(): void
    {
        $this->inTenant(function (): void {
            $ledger = app(LedgerService::class);

            $this->assertThrows(fn () => $ledger->post($this->draft()->debit(AccountCode::PspClearing, 5000)->credit(AccountCode::WalletCredit, 4000, $this->wallet)), UnbalancedEntry::class);
            $this->assertThrows(fn () => $ledger->post($this->draft()->debit(AccountCode::PspClearing, 0)->credit(AccountCode::Revenue, 0)), \InvalidArgumentException::class);
            $this->assertThrows(fn () => $ledger->post($this->draft()->debit(AccountCode::PspClearing, 100)->credit(AccountCode::WalletCredit, 100)), \InvalidArgumentException::class);
            $this->assertSame(0, JournalEntry::query()->count());
        });
    }

    public function test_a_wallet_can_never_go_negative_and_nothing_is_booked_then(): void
    {
        $this->inTenant(function (): void {
            $ledger = app(LedgerService::class);
            $ledger->post($this->draft()->debit(AccountCode::PspClearing, 1000)->credit(AccountCode::WalletCredit, 1000, $this->wallet));

            $this->assertThrows(fn () => $ledger->post($this->draft('sale')->debit(AccountCode::WalletCredit, 1001, $this->wallet)->credit(AccountCode::Revenue, 1001)), InsufficientFunds::class);

            $this->assertSame(1, JournalEntry::query()->count());
            $this->assertSame(1000, $this->balance(WalletAccount::AVAILABLE));
        });
    }

    public function test_the_same_source_is_never_booked_twice(): void
    {
        $this->inTenant(function (): void {
            $ledger = app(LedgerService::class);
            $source = (string) Str::uuid7();
            $a = $ledger->post($this->draft('topup', $source)->debit(AccountCode::PspClearing, 1000)->credit(AccountCode::WalletCredit, 1000, $this->wallet));
            $b = $ledger->post($this->draft('topup', $source)->debit(AccountCode::PspClearing, 1000)->credit(AccountCode::WalletCredit, 1000, $this->wallet));

            $this->assertSame($a->id, $b->id);
            $this->assertSame(1000, $this->balance(WalletAccount::AVAILABLE));
        });
    }

    public function test_journal_entries_and_postings_are_append_only(): void
    {
        $this->inTenant(fn () => app(LedgerService::class)->post($this->draft()->debit(AccountCode::PspClearing, 1000)->credit(AccountCode::WalletCredit, 1000, $this->wallet)));

        $this->assertThrows(fn () => DB::table('ledger_postings')->update(['amount' => 1]), QueryException::class);
        $this->assertThrows(fn () => DB::table('journal_entries')->delete(), QueryException::class);
    }

    public function test_the_hash_chain_detects_tampering(): void
    {
        $this->inTenant(function (): void {
            $ledger = app(LedgerService::class);
            foreach ([1000, 2000, 3000] as $amount) {
                $ledger->post($this->draft()->debit(AccountCode::PspClearing, $amount)->credit(AccountCode::WalletCredit, $amount, $this->wallet));
            }
            $entries = JournalEntry::query()->orderBy('id')->get();
            $this->assertNull($entries[0]->prev_hash);
            $this->assertSame($entries[0]->hash, $entries[1]->prev_hash);
            $this->assertSame($entries[1]->hash, $entries[2]->prev_hash);
            $this->assertTrue($ledger->verifyChain());

            // Someone inserts a booking directly in the database (INSERT is the only thing the
            // triggers allow): without the chain secret path through LedgerService it breaks the chain.
            $forged = (array) DB::table('journal_entries')->where('id', $entries[2]->id)->first();
            unset($forged['id']);
            DB::table('journal_entries')->insert(['uuid' => (string) Str::uuid7(), 'source_uuid' => (string) Str::uuid7(), 'hash' => str_repeat('f', 64)] + $forged);
            $this->assertFalse($ledger->verifyChain());
        });
    }

    public function test_an_entry_cannot_be_posted_for_an_event_of_another_organization(): void
    {
        $this->assertThrows(fn () => $this->tenant()->runAs($this->organization(), fn () => app(LedgerService::class)->post(
            $this->draft()->debit(AccountCode::PspClearing, 1000)->credit(AccountCode::Revenue, 1000),
        )), LogicException::class);
    }

    public function test_a_reversal_is_a_mirrored_counter_entry_and_can_happen_only_once(): void
    {
        $this->inTenant(function (): void {
            $ledger = app(LedgerService::class);
            $ledger->post($this->draft()->debit(AccountCode::PspClearing, 2000)->credit(AccountCode::WalletCredit, 2000, $this->wallet));
            $sale = $ledger->post($this->draft('sale')->debit(AccountCode::WalletCredit, 1210, $this->wallet)
                ->credit(AccountCode::Revenue, 1000)->credit(AccountCode::VatPayable, 210)->by('user', (string) Str::uuid7()));

            $source = (string) Str::uuid7();
            $reversal = $ledger->reverse($sale, 'refund', $source, 'Correctie');
            $this->assertSame($reversal->id, $ledger->reverse($sale, 'refund', $source, 'Correctie')->id, 'Idempotent on its source.');
            $this->assertThrows(fn () => $ledger->reverse($sale, 'refund', (string) Str::uuid7(), 'Nog eens'), AlreadyReversed::class);

            $this->assertSame($sale->id, $reversal->reverses_entry_id);
            $mirror = fn (JournalEntry $e) => $e->postings()->with('account')->get()
                ->map(fn ($p) => $p->account->code->value.':'.$p->direction.':'.$p->amount)->sort()->values()->all();
            $this->assertSame(
                ['2100:C:1210', '2400:D:210', '4000:D:1000'],
                $mirror($reversal),
            );
            $this->assertSame(2000, $this->balance(WalletAccount::AVAILABLE));
            $this->assertTrue($ledger->verifyChain(), 'Reversal link and actor are covered by the hash chain.');

            // Every wallet posting is in the sub-ledger with a correct running balance.
            $this->assertSame([2000, 790, 2000], WalletLedgerLine::query()->orderBy('id')->pluck('balance_after')->all());
        });
    }
}
