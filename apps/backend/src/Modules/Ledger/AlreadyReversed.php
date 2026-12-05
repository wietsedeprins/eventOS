<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger;

use EventOS\Shared\Exceptions\DomainRuleViolation;

final class AlreadyReversed extends DomainRuleViolation
{
    public function __construct()
    {
        parent::__construct('already_reversed', 'Deze boeking werd al tegengeboekt.', 409);
    }
}
