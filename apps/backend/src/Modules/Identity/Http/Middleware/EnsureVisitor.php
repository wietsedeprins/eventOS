<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Middleware;

use Closure;
use EventOS\Modules\Identity\Authorization\VisitorTokenIssuer;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Visitor boundary: only Visitor App access tokens (ability "visitor", bound to a device
 * that is not revoked) of active visitors. Organizer tokens and session cookies are refused.
 * The device is exposed as the request attribute "visitor_device".
 */
final class EnsureVisitor
{
    public function handle(Request $request, Closure $next): Response
    {
        $visitor = $request->user();
        $token = $visitor?->currentAccessToken();

        if (! $visitor instanceof Visitor || ! $token instanceof PersonalAccessToken
            || ! $token->can(VisitorTokenIssuer::ABILITY) || ! str_starts_with($token->name, VisitorDevice::TOKEN_PREFIX)) {
            throw new AuthenticationException;
        }

        $device = $visitor->devices()
            ->where('uuid', substr($token->name, strlen(VisitorDevice::TOKEN_PREFIX)))
            ->whereNull('revoked_at')
            ->first();

        if ($device === null) {
            throw new AuthenticationException;
        }

        if (! $visitor->isActive()) {
            throw new DomainRuleViolation('account_disabled', 'Dit account is gedeactiveerd.', 403);
        }

        if ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinutes(5))) {
            $device->forceFill(['last_seen_at' => now()])->save();
        }

        $request->attributes->set('visitor_device', $device);

        return $next($request);
    }
}
