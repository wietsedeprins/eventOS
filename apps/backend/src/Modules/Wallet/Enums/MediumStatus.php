<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Enums;

enum MediumStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
    case Replaced = 'replaced';
}
