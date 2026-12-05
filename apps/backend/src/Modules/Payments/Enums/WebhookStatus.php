<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Enums;

enum WebhookStatus: string
{
    case Received = 'received';
    case Processed = 'processed';
    case Ignored = 'ignored';     // valid, but nothing to do (unknown payment, stale event)
    case Rejected = 'rejected';   // signature invalid
    case Failed = 'failed';       // processing error; the provider will retry
}
