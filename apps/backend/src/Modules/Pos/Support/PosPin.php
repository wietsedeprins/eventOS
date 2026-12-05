<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Support;

/**
 * Kassa-PIN hashing. bcrypt with a fixed cost the local server can verify in reasonable time on
 * small hardware (it runs the check for every sign-in, also offline). The local server limits
 * attempts per device and staff member; the PIN never leaves the device and the local server.
 */
final class PosPin
{
    public const COST = 10;

    public static function hash(string $pin): string
    {
        return password_hash($pin, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }
}
