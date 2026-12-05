<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Support;

use Illuminate\Support\Carbon;

/** Constants and helpers of the offline payment protocol v2 (docs/OFFLINE-PROTOCOL.md). */
final class Protocol
{
    public const VERSION = 2;

    /** prev of the first record in a chain. */
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public const TIME_FORMAT = 'Y-m-d\TH:i:s.v\Z';

    public static function time(Carbon|\DateTimeInterface $time): string
    {
        return Carbon::instance($time)->utc()->format(self::TIME_FORMAT);
    }

    public static function parseTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $value) !== 1) {
            return null;
        }
        $time = Carbon::createFromFormat(self::TIME_FORMAT, $value, 'UTC');

        return $time instanceof Carbon ? $time : null;
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1;
    }

    public static function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }

    public static function isCount(mixed $value, int $min = 0): bool
    {
        return is_int($value) && $value >= $min;
    }
}
