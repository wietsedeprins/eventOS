<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Support;

use EventOS\Modules\Wallet\Qr\QrCode;

/**
 * ECDSA P-256 / SHA-256 signatures as used on the event network (protocol v2).
 *
 * Signatures are DER-encoded (SEQUENCE { r, s }) and transported as base64url without padding.
 * They are always computed over the exact payload bytes as sent; nothing is re-serialized.
 */
final class Es256
{
    public static function verify(string $message, string $signature, string $publicKeyPem): bool
    {
        $der = QrCode::base64urlDecode($signature);
        if ($der === '' || strlen($der) > 80) {
            return false;
        }
        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false || ! self::isP256($key)) {
            return false;
        }

        return openssl_verify($message, $der, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** Used by tests and the simulation tooling; production signing happens on devices. */
    public static function sign(string $message, \OpenSSLAsymmetricKey|string $privateKey): string
    {
        $signature = '';
        if (! openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('ES256 signing failed.');
        }

        return QrCode::base64url($signature);
    }

    public static function isP256(\OpenSSLAsymmetricKey $key): bool
    {
        $details = openssl_pkey_get_details($key);

        return is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC
            && ($details['ec']['curve_name'] ?? null) === 'prime256v1';
    }

    /** SHA-256 over the DER encoding of a certificate (what the local server compares on mTLS). */
    public static function certificateFingerprint(string $certificatePem): string
    {
        $fingerprint = openssl_x509_fingerprint($certificatePem, 'sha256');
        if ($fingerprint === false) {
            throw new \InvalidArgumentException('Invalid certificate.');
        }

        return strtolower($fingerprint);
    }
}
