<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Middleware;

use Closure;
use EventOS\Shared\Saas\Entitlements;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `module:pos` on organizer routes: changes need the module in the customer's plan. Reading
 * stays possible, so a customer that downgrades keeps access to its own (financial) history.
 * Runs after the tenant middleware.
 */
final class RequireModule
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly TenantContext $tenant,
    ) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        if (! $request->isMethodSafe()) {
            $this->entitlements->ensureModule($this->tenant->id(), $module);
        }

        return $next($request);
    }
}
