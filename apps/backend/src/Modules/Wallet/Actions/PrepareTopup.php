<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Wallet\Enums\TopupStatus;
use EventOS\Modules\Wallet\Models\Topup;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Prepares an online top-up. No money moves and nothing is booked in the ledger: the
 * wallet balance only changes once a payment provider confirms the payment (later sprint).
 * Idempotent on the client's Idempotency-Key.
 */
final class PrepareTopup
{
    public const TTL_MINUTES = 30;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{topup: Topup, created: bool} */
    public function __invoke(Visitor $visitor, Wallet $wallet, int $amount, string $idempotencyKey): array
    {
        $existing = $this->find($wallet, $idempotencyKey);
        if ($existing !== null) {
            return ['topup' => $this->sameRequest($existing, $amount), 'created' => false];
        }

        if (! $wallet->isActive()) {
            throw new DomainRuleViolation('wallet_not_active', 'Deze wallet is geblokkeerd of afgesloten.');
        }
        if (! in_array($wallet->event->status, [EventStatus::Published, EventStatus::Live], true)) {
            throw new DomainRuleViolation('event_not_open', 'Opwaarderen kan niet (meer) voor dit evenement.');
        }

        try {
            $topup = Topup::query()->create([
                'wallet_id' => $wallet->id,
                'channel' => 'online',
                'amount' => $amount,
                'currency' => $wallet->currency,
                'status' => TopupStatus::Prepared,
                'idempotency_key' => $idempotencyKey,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            ]);
        } catch (UniqueConstraintViolationException) {
            return ['topup' => $this->sameRequest($this->find($wallet, $idempotencyKey) ?? throw new \LogicException, $amount), 'created' => false];
        }

        $this->audit->record('topup.prepared', $topup, ['wallet' => $wallet->uuid, 'amount' => $amount], null, $visitor);

        return ['topup' => $topup, 'created' => true];
    }

    private function find(Wallet $wallet, string $key): ?Topup
    {
        return Topup::query()->where('wallet_id', $wallet->id)->where('idempotency_key', $key)->first();
    }

    private function sameRequest(Topup $topup, int $amount): Topup
    {
        if ($topup->amount !== $amount) {
            throw new DomainRuleViolation('idempotency_key_reused', 'Deze Idempotency-Key werd al gebruikt voor een ander bedrag.', 422);
        }

        return $topup;
    }
}
