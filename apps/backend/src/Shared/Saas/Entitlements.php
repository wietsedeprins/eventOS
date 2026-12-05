<?php

declare(strict_types=1);

namespace EventOS\Shared\Saas;

use EventOS\Shared\Exceptions\DomainRuleViolation;

/**
 * What a customer may use under its subscription (docs/SAAS.md). Implemented by the Billing
 * module; other modules depend on this contract only.
 *
 * Checks are for management actions of the organizer. Running operations (visitor top-ups and
 * refunds, POS sales, offline sync) are never blocked by a plan: visitors and money in flight
 * are protected.
 */
interface Entitlements
{
    public const MODULE_POS = 'pos';

    public const MODULE_CASHLESS = 'cashless';

    public const MODULE_OFFLINE = 'offline';

    public const MODULE_EXPERIENCE = 'experience';

    public const MODULE_PUSH = 'push';

    public const MODULE_WHITE_LABEL = 'white_label';

    public const MODULE_BRANDED_APP = 'branded_app';

    public const LIMIT_MEMBERS = 'max_members';

    public const LIMIT_EVENTS = 'max_events';

    public const LIMIT_TERMINALS = 'max_terminals';

    public function hasModule(int $organizationId, string $module): bool;

    /** @throws DomainRuleViolation 403 module_not_in_plan */
    public function ensureModule(int $organizationId, string $module): void;

    /**
     * Must run inside a transaction that locked the organization row (lockOrganization), so
     * concurrent requests cannot both take the last free unit.
     *
     * @throws DomainRuleViolation 403 plan_limit_reached
     */
    public function ensureWithinLimit(int $organizationId, string $limit, int $adding = 1): void;

    /** Locks the organization row for the rest of the current transaction. */
    public function lockOrganization(int $organizationId): void;
}
