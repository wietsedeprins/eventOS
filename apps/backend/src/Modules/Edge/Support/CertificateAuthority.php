<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Support;

use EventOS\Modules\Edge\Models\SiteAuthority;
use EventOS\Modules\Events\Models\Event;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The event's site CA (P-256). Issues
 *  - a serverAuth certificate for the local server, with its LAN host names / IPs as SAN;
 *  - clientAuth certificates for POS devices.
 * Only CSRs with a P-256 key are accepted; the private keys stay on the devices.
 */
final class CertificateAuthority
{
    public const SERVER = 'server';

    public const CLIENT = 'client';

    public function forEvent(Event $event): SiteAuthority
    {
        /** @var SiteAuthority|null $existing */
        $existing = SiteAuthority::query()->where('event_id', $event->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('Could not generate the site CA key.');
        }
        $days = 730;
        $csr = openssl_csr_new(['commonName' => 'EventOS Site CA '.$event->uuid, 'organizationName' => 'EventOS'], $key, ['digest_alg' => 'sha256']);
        if (! $csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('Could not create the site CA request.');
        }
        $certificate = $this->withConfig(<<<'CNF'
            [ ext ]
            basicConstraints = critical, CA:TRUE, pathlen:0
            keyUsage = critical, keyCertSign, cRLSign
            subjectKeyIdentifier = hash
            CNF, fn (string $config) => openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'], 1));

        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($key, $keyPem);

        try {
            return SiteAuthority::query()->create([
                'event_id' => $event->id,
                'certificate_pem' => $pem,
                'private_key_encrypted' => $keyPem,
                'fingerprint' => Es256::certificateFingerprint($pem),
                'last_serial' => 1,
                'expires_at' => now()->addDays($days),
            ]);
        } catch (QueryException) { // created concurrently
            return SiteAuthority::query()->where('event_id', $event->id)->firstOrFail();
        }
    }

    /**
     * @param  list<string>  $hostnames  DNS names or IP addresses (server certificates only)
     * @return array{certificate: string, fingerprint: string, public_key: string}
     */
    public function issue(SiteAuthority $authority, string $csrPem, string $type, int $days, array $hostnames = []): array
    {
        $publicKey = @openssl_csr_get_public_key($csrPem);
        if ($publicKey === false || ! Es256::isP256($publicKey)) {
            throw new DomainRuleViolation('invalid_csr', 'De CSR is ongeldig of gebruikt geen P-256-sleutel.', 422);
        }
        $details = openssl_pkey_get_details($publicKey);

        $serial = DB::transaction(function () use ($authority): int {
            /** @var SiteAuthority $locked */
            $locked = SiteAuthority::query()->whereKey($authority->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill(['last_serial' => $locked->last_serial + 1])->save();

            return $locked->last_serial;
        });

        $config = "[ ext ]\nbasicConstraints = critical, CA:FALSE\nkeyUsage = critical, digitalSignature\n";
        if ($type === self::SERVER) {
            $san = array_map(fn (string $h) => (filter_var($h, FILTER_VALIDATE_IP) !== false ? 'IP:' : 'DNS:').$h, $hostnames);
            $config .= "extendedKeyUsage = serverAuth\nsubjectAltName = ".implode(', ', $san)."\n";
        } else {
            $config .= "extendedKeyUsage = clientAuth\n";
        }

        $certificate = $this->withConfig($config, fn (string $file) => openssl_csr_sign(
            $csrPem, $authority->certificate_pem, $authority->private_key_encrypted, $days,
            ['digest_alg' => 'sha256', 'config' => $file, 'x509_extensions' => 'ext'], $serial,
        ));
        openssl_x509_export($certificate, $pem);

        return ['certificate' => $pem, 'fingerprint' => Es256::certificateFingerprint($pem), 'public_key' => (string) $details['key']];
    }

    /** Host names a local server may put in its certificate: private LAN only. */
    public static function validHostname(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) === 1;
    }

    private function withConfig(string $config, callable $sign): \OpenSSLCertificate
    {
        $file = tempnam(sys_get_temp_dir(), 'eos-ca');
        if ($file === false) {
            throw new \RuntimeException('Could not create a temporary OpenSSL config.');
        }
        try {
            file_put_contents($file, "[ req ]\ndistinguished_name = dn\n[ dn ]\n".preg_replace('/^\s+/m', '', $config));
            $certificate = $sign($file);
            if (! $certificate instanceof \OpenSSLCertificate) {
                throw new \RuntimeException('Certificate signing failed: '.openssl_error_string());
            }

            return $certificate;
        } finally {
            @unlink($file);
        }
    }
}
