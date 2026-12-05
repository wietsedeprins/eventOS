<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Enums;

enum WalletStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
    case Closed = 'closed';
}
