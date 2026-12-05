<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Domains;

/** Reads TXT records; swappable so verification is testable without the network. */
interface DnsResolver
{
    /** @return list<string> the TXT values of $name (empty when none or on lookup failure) */
    public function txt(string $name): array;
}
