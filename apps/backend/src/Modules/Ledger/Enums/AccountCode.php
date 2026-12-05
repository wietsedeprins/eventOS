<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger\Enums;

/** Chart of accounts (docs/FINANCIAL-ARCHITECTURE.md §2). */
enum AccountCode: string
{
    case PspClearing = '1100';       // online payments, until the PSP pays out
    case PspTerminalClearing = '1110'; // card payments on a POS terminal
    case Cash = '1200';
    case VisitorReceivable = '1300';
    case WalletCredit = '2100';      // per wallet: spendable credit of the visitor
    case OfflineReserved = '2110';   // per wallet: reserved for offline payments
    case DepositLiability = '2200';
    case RefundsPayable = '2300';    // refunds approved, not yet paid out
    case VatPayable = '2400';
    case Revenue = '4000';
    case PspFees = '6100';

    public function type(): string
    {
        return match ($this) {
            self::PspClearing, self::PspTerminalClearing, self::Cash, self::VisitorReceivable => 'asset',
            self::WalletCredit, self::OfflineReserved, self::DepositLiability, self::RefundsPayable, self::VatPayable => 'liability',
            self::Revenue => 'revenue',
            self::PspFees => 'expense',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::PspClearing => 'PSP-tussenrekening (online)',
            self::PspTerminalClearing => 'PSP-tussenrekening (betaalterminal)',
            self::Cash => 'Kas',
            self::VisitorReceivable => 'Vorderingen op bezoekers',
            self::WalletCredit => 'Walletsaldo bezoekers',
            self::OfflineReserved => 'Offline gereserveerd walletsaldo',
            self::DepositLiability => 'Statiegeld',
            self::RefundsPayable => 'Terug te betalen',
            self::VatPayable => 'Te betalen btw',
            self::Revenue => 'Omzet',
            self::PspFees => 'Transactiekosten',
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
