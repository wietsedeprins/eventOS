<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Finance;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Wallet\Enums\TopupStatus;
use EventOS\Modules\Wallet\Models\Purchase;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;

/**
 * Financial report of one event, in integer cents. Account balances come straight from the
 * ledger postings (source of truth); operational counts from the business tables.
 */
final class FinanceReport
{
    /** @return array<string, mixed> */
    public function for(Event $event): array
    {
        $balances = $this->accountBalances($event);
        $wallets = Wallet::query()->where('event_id', $event->id);

        $topups = Topup::query()->whereIn('wallet_id', (clone $wallets)->select('id'))
            ->where('status', TopupStatus::Succeeded->value)
            ->groupBy('channel')->selectRaw('channel, COUNT(*) AS count, SUM(amount) AS amount')->get()
            ->mapWithKeys(fn ($r) => [$r->channel => ['count' => (int) $r->count, 'amount' => (int) $r->amount]]);

        $purchases = Purchase::query()->where('event_id', $event->id)
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(amount),0) AS gross, COALESCE(SUM(vat_amount),0) AS vat, COALESCE(SUM(deposit_amount),0) AS deposit, COALESCE(SUM(refunded_amount),0) AS refunded')
            ->first();

        $vatByRate = [];
        foreach (Purchase::query()->where('event_id', $event->id)->pluck('lines') as $lines) {
            foreach ($lines as $line) {
                $rate = (string) $line['vat_rate'];
                $vatByRate[$rate] ??= ['rate' => $rate, 'gross' => 0, 'vat' => 0];
                $vatByRate[$rate]['gross'] += $line['quantity'] * $line['unit_price'];
                $vatByRate[$rate]['vat'] += $line['vat'];
            }
        }
        ksort($vatByRate);

        $refunds = Refund::query()->whereIn('wallet_id', (clone $wallets)->select('id'))
            ->groupBy('type', 'status')->selectRaw('type, status, COUNT(*) AS count, SUM(amount) AS amount')->get()
            ->map(fn ($r) => ['type' => $r->type->value, 'status' => $r->status->value, 'count' => (int) $r->count, 'amount' => (int) $r->amount])->values();

        $intents = PaymentIntent::query()->whereIn('wallet_id', (clone $wallets)->select('id'))
            ->groupBy('status')->selectRaw('status, COUNT(*) AS count, SUM(amount) AS amount')->get()
            ->mapWithKeys(fn ($r) => [$r->status->value => ['count' => (int) $r->count, 'amount' => (int) $r->amount]]);

        $walletCredit = $balances[AccountCode::WalletCredit->value] ?? 0;
        $offline = $balances[AccountCode::OfflineReserved->value] ?? 0;

        return [
            'event' => ['id' => $event->uuid, 'name' => $event->name],
            'currency' => $event->currency,
            'generated_at' => now()->toIso8601ZuluString(),
            'wallets' => [
                'count' => (clone $wallets)->count(),
                'blocked' => (clone $wallets)->where('status', 'blocked')->count(),
                'outstanding_credit' => $walletCredit + $offline,
                'available' => $walletCredit,
                'reserved_offline' => $offline,
            ],
            'topups' => [
                'by_channel' => $topups,
                'total' => $topups->sum('amount'),
                'online_payments' => $intents,
            ],
            'sales' => [
                'count' => (int) $purchases?->getAttribute('count'),
                'gross' => (int) $purchases?->getAttribute('gross'),
                'vat' => (int) $purchases?->getAttribute('vat'),
                'deposits' => (int) $purchases?->getAttribute('deposit'),
                'refunded' => (int) $purchases?->getAttribute('refunded'),
                'net_revenue' => $balances[AccountCode::Revenue->value] ?? 0,
                'vat_by_rate' => array_values($vatByRate),
            ],
            'refunds' => $refunds,
            'ledger' => [
                'accounts' => collect(AccountCode::cases())->map(fn (AccountCode $c) => [
                    'code' => $c->value, 'name' => $c->label(), 'type' => $c->type(), 'balance' => $balances[$c->value] ?? 0,
                ])->values(),
                'vat_payable' => $balances[AccountCode::VatPayable->value] ?? 0,
                'deposit_liability' => $balances[AccountCode::DepositLiability->value] ?? 0,
                'refunds_payable' => $balances[AccountCode::RefundsPayable->value] ?? 0,
                'psp_clearing' => $balances[AccountCode::PspClearing->value] ?? 0,
                'cash' => $balances[AccountCode::Cash->value] ?? 0,
            ],
            'attention' => [
                'payments_requiring_review' => PaymentIntent::query()->whereIn('wallet_id', (clone $wallets)->select('id'))->where('requires_review', true)->count(),
                'pending_refunds' => Refund::query()->whereIn('wallet_id', (clone $wallets)->select('id'))->where('status', 'pending')->count(),
                'open_payments' => PaymentIntent::query()->whereIn('wallet_id', (clone $wallets)->select('id'))->whereIn('status', [PaymentIntentStatus::Created->value, PaymentIntentStatus::Pending->value])->count(),
            ],
        ];
    }

    /**
     * Balance per account code (normal side positive), summed over all sub-accounts.
     *
     * @return array<string, int>
     */
    public function accountBalances(Event $event): array
    {
        $rows = DB::table('ledger_postings as p')
            ->join('ledger_accounts as a', 'a.id', '=', 'p.ledger_account_id')
            ->where('a.organization_id', $event->organization_id)
            ->where('a.event_id', $event->id)
            ->groupBy('a.code')
            ->selectRaw("a.code, SUM(CASE WHEN p.direction = 'D' THEN p.amount ELSE 0 END) AS debit, SUM(CASE WHEN p.direction = 'C' THEN p.amount ELSE 0 END) AS credit")
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            $code = AccountCode::from((string) $row->code);
            $balances[$code->value] = $code->normalSide() === 'D' ? (int) $row->debit - (int) $row->credit : (int) $row->credit - (int) $row->debit;
        }

        return $balances;
    }
}
