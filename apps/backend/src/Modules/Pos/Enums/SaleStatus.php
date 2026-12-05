<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Enums;

enum SaleStatus: string
{
    case Completed = 'completed';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Cancelled = 'cancelled';   // voided at the terminal shortly after the sale
}
