<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Wallet\Models\VisitorTenantConsent;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletAccount;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A visitor selects an event: records that they share their identity with the organizer
 * and opens (or returns) their wallet for that event. Idempotent.
 */
final class SelectEventWallet
{
    public const TERMS_VERSION = '2027-01';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{wallet: Wallet, created: bool} */
    public function __invoke(Visitor $visitor, Event $event): array
    {
        $this->tenant->set($event->organization);

        $existing = Wallet::query()->where('event_id', $event->id)->where('visitor_id', $visitor->id)->first();
        if ($existing !== null) {
            return ['wallet' => $existing, 'created' => false];
        }

        try {
            $wallet = DB::transaction(function () use ($visitor, $event): Wallet {
                VisitorTenantConsent::query()->firstOrCreate(
                    ['visitor_id' => $visitor->id],
                    ['terms_version' => self::TERMS_VERSION, 'granted_at' => now()],
                );

                $wallet = Wallet::query()->create([
                    'event_id' => $event->id,
                    'visitor_id' => $visitor->id,
                    'currency' => $event->currency,
                ]);
                foreach ([WalletAccount::AVAILABLE, WalletAccount::OFFLINE_RESERVED] as $type) {
                    WalletAccount::query()->create(['wallet_id' => $wallet->id, 'type' => $type, 'updated_at' => now()]);
                }

                return $wallet;
            });
        } catch (UniqueConstraintViolationException) {
            // Double tap / two devices at once: the other request created it.
            return ['wallet' => Wallet::query()->where('event_id', $event->id)->where('visitor_id', $visitor->id)->firstOrFail(), 'created' => false];
        }

        $this->audit->record('wallet.created', $wallet, ['event' => $event->uuid], null, $visitor);

        return ['wallet' => $wallet, 'created' => true];
    }
}
