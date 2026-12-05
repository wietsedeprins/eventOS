<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Http\Middleware;

use Closure;
use EventOS\Modules\Tenancy\Http\Middleware\ResolveOrganization;
use EventOS\Modules\WhiteLabel\Domains\CustomDomains;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request on a customer's verified portal domain (docs/WHITE-LABEL.md §4):
 *  - the hostname becomes a Sanctum stateful domain for this request only, so the SPA on that
 *    domain can use its session cookie (host-only cookie: never shared with other hosts);
 *  - the request is bound to that organization: ResolveOrganization answers 404 for any other
 *    organization, so a branded portal can never be used to reach another customer's data.
 * Unknown or unverified hosts change nothing.
 */
final class BindCustomDomain
{
    public const ATTRIBUTE = ResolveOrganization::CUSTOM_DOMAIN_ATTRIBUTE;

    public function handle(Request $request, Closure $next): Response
    {
        $found = CustomDomains::find($request->getHost());

        if ($found !== null && $found['purpose'] === 'portal') {
            $request->attributes->set(self::ATTRIBUTE, $found['organization_id']);
            $stateful = (array) config('sanctum.stateful', []);
            $host = $request->getHost();
            $port = $request->getPort();
            $entry = in_array($port, [80, 443], true) ? $host : "{$host}:{$port}";
            if (! in_array($entry, $stateful, true)) {
                config(['sanctum.stateful' => [...$stateful, $entry]]);
            }
        }

        return $next($request);
    }
}
