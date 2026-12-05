<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Middleware;

use Closure;
use EventOS\Modules\Tenancy\Http\Middleware\ResolveOrganization;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Guards the Platform Admin boundary. Non-admins get 404 (the boundary is not advertised).
 * An optional IP allowlist (EVENTOS_ADMIN_IP_ALLOWLIST) adds a network-level restriction.
 */
final class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Never through a customer's own portal domain (docs/WHITE-LABEL.md §4).
        $onCustomerDomain = $request->attributes->get(ResolveOrganization::CUSTOM_DOMAIN_ATTRIBUTE) !== null;

        if ($user === null || ! $user->is_platform_admin || ! $user->isActive() || $onCustomerDomain) {
            throw new NotFoundHttpException;
        }

        $allowlist = array_filter(array_map('trim', explode(',', (string) config('eventos.admin_ip_allowlist'))));

        if ($allowlist !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowlist)) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
