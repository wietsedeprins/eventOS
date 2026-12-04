<?php

declare(strict_types=1);

namespace EventOS\Shared\Tenancy;

use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use LogicException;

/**
 * The organization (tenant) the current request or job operates in.
 *
 * Registered as a *scoped* singleton: it is reset after every request/job, so a
 * long-running worker can never leak one tenant's context into the next request.
 */
final class TenantContext
{
    private ?Organization $organization = null;

    private ?Membership $membership = null;

    public function set(Organization $organization, ?Membership $membership = null): void
    {
        if ($this->organization !== null && $this->organization->getKey() !== $organization->getKey()) {
            throw new LogicException('Tenant context is already bound to another organization.');
        }

        if ($membership !== null && $membership->organization_id !== $organization->getKey()) {
            throw new LogicException('Membership does not belong to the given organization.');
        }

        $this->organization = $organization;
        $this->membership = $membership;
    }

    public function has(): bool
    {
        return $this->organization !== null;
    }

    public function organization(): Organization
    {
        return $this->organization ?? throw new MissingTenantContext;
    }

    public function id(): int
    {
        return (int) $this->organization()->getKey();
    }

    /** The membership of the authenticated user in the current organization, if any. */
    public function membership(): ?Membership
    {
        return $this->membership;
    }

    public function clear(): void
    {
        $this->organization = null;
        $this->membership = null;
    }

    /**
     * Run a callback inside the context of an organization (for jobs, commands and tests).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(Organization $organization, callable $callback): mixed
    {
        $previous = [$this->organization, $this->membership];
        $this->organization = $organization;
        $this->membership = null;

        try {
            return $callback();
        } finally {
            [$this->organization, $this->membership] = $previous;
        }
    }
}
