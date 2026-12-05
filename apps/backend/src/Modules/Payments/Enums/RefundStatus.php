<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
