<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Enums;

enum TopupStatus: string
{
    /** Amount chosen; no payment started yet (Sprint 3 rows only). */
    case Prepared = 'prepared';
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
