<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger;

use DateTimeInterface;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Ledger\Enums\AccountCode;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Wallet\Models\Wallet;

/** A balanced set of postings for one business event, handed to LedgerService::post(). */
final class JournalEntryDraft
{
    /** @var list<array{code: AccountCode, wallet: Wallet|null, direction: 'D'|'C', amount: int}> */
    public array $postings = [];

    public function __construct(
        public readonly Event $event,
        public readonly string $type,
        public readonly string $sourceType,
        public readonly string $sourceUuid,
        public readonly ?string $description = null,
        public readonly ?DateTimeInterface $occurredAt = null,
    ) {}

    /** The entry this one corrects (tegenboeking). Set by LedgerService::reverse(). */
    public ?JournalEntry $reverses = null;

    /** Who caused the entry: user | visitor | system | provider. */
    public ?string $actorType = null;

    public ?string $actorUuid = null;

    public function by(string $type, ?string $uuid = null): self
    {
        $this->actorType = $type;
        $this->actorUuid = $uuid;

        return $this;
    }

    public function debit(AccountCode $code, int $amount, ?Wallet $wallet = null): self
    {
        $this->postings[] = ['code' => $code, 'wallet' => $wallet, 'direction' => 'D', 'amount' => $amount];

        return $this;
    }

    public function credit(AccountCode $code, int $amount, ?Wallet $wallet = null): self
    {
        $this->postings[] = ['code' => $code, 'wallet' => $wallet, 'direction' => 'C', 'amount' => $amount];

        return $this;
    }
}
