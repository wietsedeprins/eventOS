<?php

declare(strict_types=1);

namespace EventOS\Modules\Privacy;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Wallet\Models\VisitorTenantConsent;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Right to erasure for a visitor account (GDPR art. 17, docs/GDPR.md §4).
 *
 * What is erased: name, e-mail, password, devices, sessions and refresh tokens, consents.
 * What is kept, anonymously: wallets, payments, refunds and the ledger. They are bookkeeping
 * records with a legal retention duty (art. 17(3)(b); Belgian accounting law: 7 years) and
 * still refer to the now anonymous visitor row. No financial record is changed or deleted.
 *
 * Refused while money is still owed to the visitor (a balance, a pending refund or an active
 * reservation): erasing first would make it impossible to pay it back. The visitor requests a
 * refund first; the app explains this.
 */
final class EraseVisitor
{
    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit, private readonly AccessLog $access) {}

    public function handle(Visitor $visitor): void
    {
        $this->ensureNothingOwed($visitor);

        DB::transaction(function () use ($visitor): void {
            $locked = Visitor::query()->lockForUpdate()->findOrFail($visitor->id);
            if ($locked->anonymized_at !== null) {
                return;
            }

            $uuid = $locked->uuid;
            $devices = VisitorDevice::query()->where('visitor_id', $locked->id)->pluck('id');
            DB::table('visitor_refresh_tokens')->whereIn('visitor_device_id', $devices)->delete();
            // Reservations keep their (nullable) device reference out of the way of the delete.
            WalletReservation::acrossTenants()->whereIn('visitor_device_id', $devices)->update(['visitor_device_id' => null]);
            VisitorDevice::query()->where('visitor_id', $locked->id)->delete();
            $locked->tokens()->delete();
            DB::table('visitor_password_reset_tokens')->where('email', $locked->email)->delete();
            VisitorTenantConsent::acrossTenants()->where('visitor_id', $locked->id)->delete();

            $locked->forceFill([
                'name' => 'Verwijderde bezoeker',
                'email' => 'erased+'.$uuid.'@invalid.eventos',
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(64)),
                'status' => UserStatus::Disabled,
                'last_login_at' => null,
                'anonymized_at' => now(),
            ])->save();

            $this->audit->record('privacy.visitor_erased', $locked, ['visitor' => $uuid], false, $locked);
            $this->access->record('visitor', $uuid, 'erase', 1, null);
        });
    }

    private function ensureNothingOwed(Visitor $visitor): void
    {
        $wallets = Wallet::acrossTenants()->with('event.organization')->where('visitor_id', $visitor->id)->get();

        foreach ($wallets as $wallet) {
            $owed = $this->tenant->runAs($wallet->event->organization, function () use ($wallet): bool {
                $balances = $wallet->balances();

                return (int) $balances['available'] + (int) $balances['reserved_offline'] > 0
                    || Refund::query()->where('wallet_id', $wallet->id)->where('status', RefundStatus::Pending)->exists()
                    || WalletReservation::query()->where('wallet_id', $wallet->id)->where('status', 'active')->exists();
            });

            if ($owed) {
                throw new DomainRuleViolation('wallet_balance_remaining', 'Je hebt nog saldo, een lopende terugbetaling of reservering. Vraag eerst je saldo terug; daarna kan je je account verwijderen.', 409, ['wallet' => $wallet->uuid]);
            }
        }
    }
}
