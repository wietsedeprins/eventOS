<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Enums;

enum TopupStatus: string
{
    /** Amount chosen in the app; no payment started yet (no PSP in this sprint). */
    case Prepared = 'prepared';
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
