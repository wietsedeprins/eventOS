<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Http\Controllers\Public;

use EventOS\Modules\WhiteLabel\Domains\CustomDomains;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "ask" endpoint of the reverse proxy's on-demand TLS (Caddy): a certificate is only requested
 * for a verified customer domain. Protected by a shared token; without a configured token the
 * endpoint refuses everything (no open fallback that would let anyone trigger certificates).
 */
final class TlsAskController
{
    public function __invoke(Request $request): Response
    {
        $expected = (string) config('eventos.white_label.tls_ask_token', '');
        $given = (string) $request->query('token', '');
        $domain = (string) $request->query('domain', '');

        $allowed = $expected !== ''
            && hash_equals($expected, $given)
            && CustomDomains::find($domain) !== null;

        return response('', $allowed ? 200 : 404);
    }
}
