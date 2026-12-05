<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Domains;

use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Str;

/**
 * Normalises and checks a customer hostname. Refuses IP addresses, single labels, reserved
 * names and every hostname of the platform itself (or below it): a customer can never take
 * over the portal, the admin or another customer's subdomain.
 */
final class Hostname
{
    private const RESERVED_SUFFIXES = ['localhost', 'local', 'internal', 'test', 'invalid', 'example', 'onion', 'arpa'];

    public static function normalize(string $input): string
    {
        $host = Str::lower(trim($input));
        $host = rtrim($host, '.');

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $host)) {
            $host = (string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }

        $labels = explode('.', $host);
        $valid = strlen($host) <= 253
            && count($labels) >= 2
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && ! preg_match('/^[0-9.]+$/', $host)
            && array_reduce($labels, fn (bool $ok, string $l) => $ok && preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $l) === 1, true)
            && preg_match('/[a-z]/', end($labels)) === 1;

        if (! $valid) {
            throw new DomainRuleViolation('invalid_hostname', 'Geef een geldige domeinnaam op, bijvoorbeeld tickets.jouwfestival.be.', 422);
        }

        if (in_array(end($labels), self::RESERVED_SUFFIXES, true) || self::isPlatformHost($host)) {
            throw new DomainRuleViolation('hostname_not_allowed', 'Deze domeinnaam kan niet gebruikt worden.', 422);
        }

        return $host;
    }

    /** The platform's own hostnames and everything below them. */
    public static function isPlatformHost(string $host): bool
    {
        foreach (self::platformHosts() as $platform) {
            if ($host === $platform || str_ends_with($host, '.'.$platform)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public static function platformHosts(): array
    {
        $hosts = array_filter(array_map('trim', explode(',', (string) config('eventos.white_label.platform_hosts', ''))));
        foreach ([config('eventos.portal_url'), config('app.url')] as $url) {
            $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
            if (is_string($host) && $host !== '') {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique(array_map(fn ($h) => Str::lower($h), $hosts)));
    }
}
