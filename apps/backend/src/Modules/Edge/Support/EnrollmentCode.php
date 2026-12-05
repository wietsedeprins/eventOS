<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Support;

/**
 * One-time enrollment codes (local servers and POS devices): 16 characters of an unambiguous
 * alphabet in groups of 4 (~80 bits), valid for 15 minutes, stored only as SHA-256.
 */
final class EnrollmentCode
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $chars = '';
        for ($i = 0; $i < 16; $i++) {
            $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return implode('-', str_split($chars, 4));
    }

    public static function hash(string $code): string
    {
        return hash('sha256', 'eventos-enrollment|'.strtoupper(str_replace([' ', '-'], '', $code)));
    }
}
