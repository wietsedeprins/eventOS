<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Enums;

enum MembershipStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
