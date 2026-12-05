<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Enums;

enum RefundType: string
{
    /** A sale is voided or (partly) refunded: the amount goes back to the wallet. */
    case Sale = 'sale';

    /** Wallet credit is paid back to the visitor through the payment provider. */
    case Payout = 'payout';
}
