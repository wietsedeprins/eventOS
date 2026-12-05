<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Middleware;

use Closure;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A disabled account cannot use any token that may still exist. */
final class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Organizer and admin routes only accept organizer accounts. A Visitor App token is
        // a valid Sanctum token too, but must never reach this boundary.
        if ($user !== null && ! $user instanceof User) {
            throw new AuthenticationException;
        }

        if ($user !== null && ! $user->isActive()) {
            throw new DomainRuleViolation('account_disabled', 'Dit account is gedeactiveerd.', 403);
        }

        return $next($request);
    }
}
