<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Wallet\Enums\MediumStatus;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletMedium;
use EventOS\Modules\Wallet\Qr\QrCode;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/** Issue, renew and block the personal QR code of a wallet. */
final class ManageQrCode
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Issues a new QR medium bound to the calling device. An active one is marked
     * `replaced` in the same transaction, so old codes (and screenshots of them) stop working.
     *
     * @return array{medium: WalletMedium, secret: string, replaced: WalletMedium|null}
     */
    public function issue(Visitor $visitor, Wallet $wallet, ?VisitorDevice $device): array
    {
        if (! $wallet->isActive()) {
            throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
        }

        $secret = QrCode::newSecret();

        [$medium, $replaced] = DB::transaction(function () use ($wallet, $device, $secret): array {
            // Serializes concurrent issue/block calls for this wallet.
            Wallet::query()->whereKey($wallet->id)->lockForUpdate()->first();

            $replaced = WalletMedium::query()->where('wallet_id', $wallet->id)
                ->where('type', WalletMedium::TYPE_QR)->where('status', MediumStatus::Active)->first();
            $replaced?->forceFill(['status' => MediumStatus::Replaced, 'replaced_at' => now()])->save();

            $medium = new WalletMedium([
                'wallet_id' => $wallet->id,
                'type' => WalletMedium::TYPE_QR,
                'secret_encrypted' => $secret,
                'visitor_device_id' => $device?->id,
                'status' => MediumStatus::Active,
                'linked_at' => now(),
            ]);
            $medium->uuid = $medium->newUniqueId();
            $medium->identifier_hash = hash('sha256', $medium->uuid);
            $medium->save();

            return [$medium, $replaced];
        });

        $this->audit->record($replaced ? 'wallet.qr_renewed' : 'wallet.qr_issued', $medium, array_filter([
            'wallet' => $wallet->uuid,
            'replaced' => $replaced?->uuid,
        ]), null, $visitor);

        return ['medium' => $medium, 'secret' => $secret, 'replaced' => $replaced];
    }

    /** Blocks the active QR code (lost/stolen phone). Payments with it are refused from now on. */
    public function block(Visitor $visitor, Wallet $wallet, string $reason): WalletMedium
    {
        $medium = DB::transaction(function () use ($wallet, $reason): WalletMedium {
            Wallet::query()->whereKey($wallet->id)->lockForUpdate()->first();

            $medium = WalletMedium::query()->where('wallet_id', $wallet->id)
                ->where('type', WalletMedium::TYPE_QR)->where('status', MediumStatus::Active)->first()
                ?? throw new DomainRuleViolation('no_active_qr', 'Er is geen actieve QR-code om te blokkeren.');

            $medium->forceFill(['status' => MediumStatus::Blocked, 'blocked_reason' => $reason, 'blocked_at' => now()])->save();

            return $medium;
        });

        $this->audit->record('wallet.qr_blocked', $medium, ['wallet' => $wallet->uuid, 'reason' => $reason], null, $visitor);

        return $medium;
    }
}
