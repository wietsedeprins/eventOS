<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments;

/**
 * Removes card data from provider payloads before anything is stored: keys that hold card
 * numbers, security codes, expiry dates or track data are dropped, and any remaining digit
 * run that looks like a card number (13–19 digits, optionally spaced) is redacted.
 */
final class PayloadSanitizer
{
    private const FORBIDDEN_KEY = '/^(card_?number|number|pan|cvc|cvv|cvc2|cvv2|security_?code|exp(iry)?(_?(month|year|date))?|track_?\d?|pin|iban)$/i';

    private const CARD_LIKE = '/\b(?:\d[ -]?){12,18}\d\b/';

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    public static function clean(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match(self::FORBIDDEN_KEY, $key) === 1) {
                continue;
            }
            $clean[$key] = match (true) {
                is_array($value) => self::clean($value),
                is_string($value) => preg_replace(self::CARD_LIKE, '[redacted]', $value),
                default => $value,
            };
        }

        return $clean;
    }

    /** @param  array<mixed>|null  $method  keeps only brand and last4 */
    public static function paymentMethod(?array $method): ?array
    {
        if ($method === null) {
            return null;
        }
        $brand = isset($method['brand']) && is_string($method['brand']) ? substr($method['brand'], 0, 20) : null;
        $last4 = isset($method['last4']) && is_string($method['last4']) && preg_match('/^\d{4}$/', $method['last4']) === 1 ? $method['last4'] : null;

        return array_filter(['brand' => $brand, 'last4' => $last4], fn ($v) => $v !== null) ?: null;
    }
}
