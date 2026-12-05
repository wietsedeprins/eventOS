<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Http\Middleware;

use Closure;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Edge API boundary: only an enrolled, active local server (bearer token issued at enrollment,
 * stored as SHA-256). The server's organization becomes the tenant context, so every query of
 * the request is limited to that organization; controllers further limit it to the server's event.
 */
final class AuthenticateLocalServer
{
    public const ATTRIBUTE = 'edge.local_server';

    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $server = is_string($token) && str_starts_with($token, 'eosls_')
            ? LocalServer::acrossTenants()->where('token_hash', hash('sha256', $token))->first()
            : null;
        if ($server === null || ! $server->isActive()) {
            throw new DomainRuleViolation('edge_unauthenticated', 'Onbekende of ingetrokken Local Server.', 401);
        }

        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($server->organization_id);
        if (in_array($organization->status, [OrganizationStatus::Suspended, OrganizationStatus::Closed], true)) {
            throw new DomainRuleViolation('organization_inactive', 'Deze organisatie is geschorst of afgesloten.', 403);
        }
        $this->tenant->set($organization);
        $request->attributes->set(self::ATTRIBUTE, $server);

        LocalServer::acrossTenants()->whereKey($server->id)->update(['last_seen_at' => now()]);

        return $next($request);
    }

    public static function server(Request $request): LocalServer
    {
        /** @var LocalServer $server */
        $server = $request->attributes->get(self::ATTRIBUTE);

        return $server;
    }
}
