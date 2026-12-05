<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Domains;

final class SystemDnsResolver implements DnsResolver
{
    public function txt(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT);
        if (! is_array($records)) {
            return [];
        }

        return array_values(array_map(
            fn (array $r): string => isset($r['entries']) ? implode('', $r['entries']) : (string) ($r['txt'] ?? ''),
            $records,
        ));
    }
}
