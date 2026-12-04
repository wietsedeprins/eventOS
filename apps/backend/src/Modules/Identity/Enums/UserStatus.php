<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Enums;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}
