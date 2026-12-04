<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Middleware;

use Closure;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A disabled account cannot use any token that may still exist. */
final class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->isActive()) {
            throw new DomainRuleViolation('account_disabled', 'Dit account is gedeactiveerd.', 403);
        }

        return $next($request);
    }
}
