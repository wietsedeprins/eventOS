<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Domains;

use EventOS\Modules\WhiteLabel\Models\Domain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Lookup of verified custom hostnames (cached briefly; cleared on every status change). */
final class CustomDomains
{
    private const TTL_SECONDS = 60;

    /** @return array{organization_id: int, purpose: string}|null */
    public static function find(string $host): ?array
    {
        $host = Str::lower(rtrim($host, '.'));
        // A customer domain is never an IP address or a single label (localhost, a container
        // name): those requests skip the lookup entirely, without touching the cache.
        if ($host === '' || strlen($host) > 253 || ! str_contains($host, '.')
            || filter_var($host, FILTER_VALIDATE_IP) !== false || Hostname::isPlatformHost($host)) {
            return null;
        }

        $found = Cache::remember(self::key($host), self::TTL_SECONDS, function () use ($host): array {
            $domain = Domain::acrossTenants()
                ->where('hostname', $host)
                ->where('status', Domain::VERIFIED)
                ->whereHas('organization', fn ($q) => $q->where('status', '!=', 'closed'))
                ->first(['organization_id', 'purpose']);

            return $domain === null ? [] : ['organization_id' => (int) $domain->organization_id, 'purpose' => (string) $domain->purpose];
        });

        return $found === [] ? null : $found;
    }

    public static function forget(string $host): void
    {
        Cache::forget(self::key(Str::lower($host)));
    }

    private static function key(string $host): string
    {
        return 'white_label:domain:'.hash('sha256', $host);
    }
}
