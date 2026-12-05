<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger;

use EventOS\Shared\Exceptions\DomainRuleViolation;

final class InsufficientFunds extends DomainRuleViolation
{
    public function __construct()
    {
        parent::__construct('insufficient_funds', 'Onvoldoende saldo op de wallet.', 409);
    }
}
