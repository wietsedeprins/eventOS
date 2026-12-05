<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Middleware;

use Closure;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves {organization} from the route, verifies the authenticated user's membership
 * and binds the TenantContext. Runs after authentication and BEFORE route model binding
 * (see middleware priority in bootstrap/app.php), so every other bound model is already
 * tenant-scoped when it is resolved.
 *
 * A non-member gets 404, never 403: the existence of other organizations is not revealed.
 */
final class ResolveOrganization
{
    /** Set by WhiteLabel's BindCustomDomain on a verified custom portal domain. */
    public const CUSTOM_DOMAIN_ATTRIBUTE = 'eventos.custom_domain.organization_id';

    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $value = $route?->parameter('organization');
        $user = $request->user();

        if ($user === null || ! is_string($value) || ! Str::isUuid($value)) {
            throw new NotFoundHttpException;
        }

        $organization = Organization::query()->where('uuid', $value)->first();
        $membership = $organization === null ? null : Membership::acrossTenants()
            ->with('role')
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->first();

        if ($organization === null || $membership === null) {
            throw new NotFoundHttpException;
        }

        // On a customer's own portal domain only that customer exists (BindCustomDomain).
        $boundTo = $request->attributes->get(self::CUSTOM_DOMAIN_ATTRIBUTE);
        if ($boundTo !== null && (int) $boundTo !== $organization->id) {
            throw new NotFoundHttpException;
        }

        if ($membership->status === MembershipStatus::Suspended) {
            throw new DomainRuleViolation('membership_suspended', 'Je lidmaatschap van deze organisatie is opgeschort.', 403);
        }

        $this->guardOrganizationStatus($organization, $request);

        $this->tenant->set($organization, $membership);
        $route->setParameter('organization', $organization);

        try {
            return $next($request);
        } finally {
            // The response is fully built at this point; never let the context outlive the request.
            $this->tenant->clear();
        }
    }

    private function guardOrganizationStatus(Organization $organization, Request $request): void
    {
        $isRead = $request->isMethodSafe();
        $isOrganizationRecord = $request->route()?->getName() === 'organizations.show';

        if ($organization->status === OrganizationStatus::Closed && ! ($isRead && $isOrganizationRecord)) {
            throw new DomainRuleViolation('organization_closed', 'Deze organisatie is afgesloten.', 403);
        }

        if ($organization->status === OrganizationStatus::Suspended && ! $isRead) {
            throw new DomainRuleViolation('organization_suspended', 'Deze organisatie is opgeschort; enkel raadplegen is mogelijk.', 403);
        }
    }
}
