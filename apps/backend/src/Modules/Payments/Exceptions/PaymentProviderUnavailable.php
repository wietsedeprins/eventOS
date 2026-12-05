<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Exceptions;

use EventOS\Shared\Exceptions\DomainRuleViolation;

final class PaymentProviderUnavailable extends DomainRuleViolation
{
    public function __construct(string $detail = '')
    {
        parent::__construct('payment_provider_unavailable', 'De betaalprovider is tijdelijk niet bereikbaar. Probeer het later opnieuw.'.($detail !== '' ? " ({$detail})" : ''), 503);
    }
}
