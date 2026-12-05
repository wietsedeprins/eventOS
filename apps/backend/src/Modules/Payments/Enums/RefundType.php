<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Enums;

enum RefundType: string
{
    /** A sale is (partly) cancelled: the amount goes back to the wallet. */
    case Purchase = 'purchase';

    /** Wallet credit is paid back to the visitor through the payment provider. */
    case Payout = 'payout';
}
