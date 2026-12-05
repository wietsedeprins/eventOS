<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger\Enums;

/** Chart of accounts (docs/FINANCIAL-ARCHITECTURE.md §2). */
enum AccountCode: string
{
    case PspClearing = '1100';
    case Cash = '1200';
    case VisitorReceivable = '1300';
    case WalletCredit = '2100';      // per wallet: spendable credit of the visitor
    case OfflineReserved = '2110';   // per wallet: reserved for offline payments
    case DepositLiability = '2200';
    case VatPayable = '2400';
    case Revenue = '4000';
    case PspFees = '6100';

    public function type(): string
    {
        return match ($this) {
            self::PspClearing, self::Cash, self::VisitorReceivable => 'asset',
            self::WalletCredit, self::OfflineReserved, self::DepositLiability, self::VatPayable => 'liability',
            self::Revenue => 'revenue',
            self::PspFees => 'expense',
        };
    }

    public function normalSide(): string
    {
        return in_array($this->type(), ['asset', 'expense'], true) ? 'D' : 'C';
    }

    public function isWalletAccount(): bool
    {
        return $this === self::WalletCredit || $this === self::OfflineReserved;
    }
}
