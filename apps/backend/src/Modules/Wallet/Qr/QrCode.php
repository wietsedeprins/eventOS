<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Qr;

/**
 * Rotating personal QR code ("EOS1").
 *
 * The app holds a per-medium secret (secure storage) and shows
 *   EOS1:{medium_uuid}:{step}:{mac}
 * where step = floor(unix_time / 30) and mac = base64url(HMAC-SHA256(secret, "EOS1:{medium_uuid}:{step}"))
 * truncated to the first 16 bytes. A screenshot is therefore only valid for ~1 minute, and a
 * blocked or replaced medium is refused even when the code itself is correct.
 *
 * The Flutter app implements the same algorithm (lib/features/qr/domain/qr_code_generator.dart);
 * both sides are tested against the same vectors.
 */
final class QrCode
{
    public const VERSION = 'EOS1';

    public const STEP_SECONDS = 30;

    /** Accepted clock skew in steps on each side. */
    public const WINDOW = 1;

    public const SECRET_BYTES = 32;

    public static function newSecret(): string
    {
        return self::base64url(random_bytes(self::SECRET_BYTES));
    }

    public static function step(int $unixTime): int
    {
        return intdiv($unixTime, self::STEP_SECONDS);
    }

    /** @param  string  $secret  base64url-encoded secret as handed to the app */
    public static function generate(string $mediumUuid, string $secret, int $step): string
    {
        $message = self::VERSION.':'.$mediumUuid.':'.$step;
        $mac = substr(hash_hmac('sha256', $message, self::base64urlDecode($secret), true), 0, 16);

        return $message.':'.self::base64url($mac);
    }

    /** @return array{medium: string, step: int}|null */
    public static function parse(string $code): ?array
    {
        if (preg_match('/^EOS1:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}):(\d{1,12}):([A-Za-z0-9_-]{22})$/', $code, $m) !== 1) {
            return null;
        }

        return ['medium' => $m[1], 'step' => (int) $m[2]];
    }

    /** Constant-time check of a scanned code against the medium secret, with ±WINDOW steps. */
    public static function verify(string $code, string $mediumUuid, string $secret, int $unixTime): bool
    {
        $parsed = self::parse($code);
        if ($parsed === null || ! hash_equals($mediumUuid, $parsed['medium'])) {
            return false;
        }

        $now = self::step($unixTime);
        if (abs($parsed['step'] - $now) > self::WINDOW) {
            return false;
        }

        return hash_equals(self::generate($mediumUuid, $secret, $parsed['step']), $code);
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64urlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
