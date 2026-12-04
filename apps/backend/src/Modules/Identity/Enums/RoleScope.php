<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Enums;

enum RoleScope: string
{
    case Organization = 'organization';
    case Event = 'event';
}
