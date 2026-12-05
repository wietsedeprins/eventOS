<?php

declare(strict_types=1);

namespace EventOS\Modules\Privacy;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\VisitorTenantConsent;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Modules\Wallet\WalletStatement;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Everything EventOS holds about one visitor, in one machine-readable document (GDPR art. 15
 * and 20, docs/GDPR.md §4). Each wallet is read inside its own organization's tenant context.
 * Never includes secrets (password hash, token hashes, device keys).
 */
final class VisitorDataExport
{
    /** Hard cap per wallet; a wallet with more entries says so (`truncated`). */
    private const MAX_ENTRIES_PER_WALLET = 10_000;

    public function __construct(private readonly TenantContext $tenant, private readonly WalletStatement $statement) {}

    /** @return array<string, mixed> */
    public function build(Visitor $visitor): array
    {
        $wallets = Wallet::acrossTenants()->with('event.organization')->where('visitor_id', $visitor->id)->orderBy('id')->get();

        return [
            'format' => 'eventos-visitor-export/1',
            'generated_at' => now()->toIso8601ZuluString(),
            'controller_note' => 'Elke organisator is verwerkingsverantwoordelijke voor de gegevens van zijn evenementen; EventOS is verwerker. Zie de privacyverklaring van de organisator.',
            'profile' => [
                'id' => $visitor->uuid,
                'name' => $visitor->name,
                'email' => $visitor->email,
                'email_verified_at' => $visitor->email_verified_at?->toIso8601ZuluString(),
                'locale' => $visitor->locale,
                'status' => $visitor->status->value,
                'created_at' => $visitor->created_at?->toIso8601ZuluString(),
                'last_login_at' => $visitor->last_login_at?->toIso8601ZuluString(),
            ],
            'devices' => VisitorDevice::query()->where('visitor_id', $visitor->id)->orderBy('id')->get()->map(fn (VisitorDevice $d) => [
                'id' => $d->uuid, 'name' => $d->name, 'platform' => $d->platform, 'app_version' => $d->app_version,
                'last_seen_at' => $d->last_seen_at?->toIso8601ZuluString(), 'revoked_at' => $d->revoked_at?->toIso8601ZuluString(),
                'created_at' => $d->created_at?->toIso8601ZuluString(),
            ])->all(),
            'consents' => VisitorTenantConsent::acrossTenants()->with('organization')->where('visitor_id', $visitor->id)->get()->map(fn (VisitorTenantConsent $c) => [
                'organization' => $c->organization->name, 'terms_version' => $c->terms_version, 'marketing' => (bool) $c->marketing,
                'granted_at' => $c->granted_at?->toIso8601ZuluString(), 'revoked_at' => $c->revoked_at?->toIso8601ZuluString(),
            ])->all(),
            'wallets' => $wallets->map(fn (Wallet $wallet) => $this->tenant->runAs($wallet->event->organization, fn () => $this->wallet($wallet)))->all(),
            'access_log' => DB::table('personal_data_access_logs as l')
                ->leftJoin('organizations as o', 'o.id', '=', 'l.organization_id')
                ->where('l.subject_type', 'visitor')->where('l.subject_uuid', $visitor->uuid)
                ->orderBy('l.id')
                ->get(['o.name as organization', 'l.action', 'l.occurred_at'])
                ->map(fn ($r) => ['organization' => $r->organization ?? 'EventOS', 'action' => $r->action, 'at' => Carbon::parse($r->occurred_at)->toIso8601ZuluString()])
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function wallet(Wallet $wallet): array
    {
        $entries = [];
        $before = null;
        do {
            $page = $this->statement->page($wallet, $before, 200);
            array_push($entries, ...$page['data']);
            $before = $page['meta']['next_before'];
        } while ($before !== null && count($entries) < self::MAX_ENTRIES_PER_WALLET);

        return [
            'id' => $wallet->uuid,
            'organization' => $wallet->event->organization->name,
            'event' => $wallet->event->name,
            'status' => $wallet->status->value,
            'currency' => $wallet->currency,
            'balances' => $wallet->balances(),
            'created_at' => $wallet->created_at?->toIso8601ZuluString(),
            'transactions' => $entries,
            'truncated' => $before !== null,
            'topups' => Topup::query()->where('wallet_id', $wallet->id)->orderBy('id')->get()->map(fn (Topup $t) => [
                'id' => $t->uuid, 'channel' => $t->channel, 'amount' => $t->amount, 'currency' => $t->currency,
                'status' => $t->status->value ?? $t->status, 'created_at' => $t->created_at?->toIso8601ZuluString(),
            ])->all(),
            'refunds' => Refund::query()->where('wallet_id', $wallet->id)->orderBy('id')->get()->map(fn (Refund $r) => [
                'id' => $r->uuid, 'type' => $r->type->value ?? $r->type, 'amount' => $r->amount, 'currency' => $r->currency,
                'status' => $r->status->value ?? $r->status, 'created_at' => $r->created_at?->toIso8601ZuluString(),
            ])->all(),
            'reservations' => WalletReservation::query()->where('wallet_id', $wallet->id)->orderBy('id')->get()->map(fn (WalletReservation $r) => [
                'id' => $r->uuid, 'amount' => $r->amount, 'status' => $r->status->value ?? $r->status,
                'created_at' => $r->created_at?->toIso8601ZuluString(),
            ])->all(),
        ];
    }
}
