<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Saas;

use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\LimitOverride;
use EventOS\Modules\Billing\Models\ModuleOverride;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Saas\Entitlements;
use Illuminate\Support\Facades\DB;

/**
 * Resolves a customer's modules and limits:
 *  1. the plan of the current subscription,
 *  2. overridden per customer by a Platform Admin (organization_*_overrides),
 *  3. a cancelled subscription keeps no module; a customer without any subscription is not
 *     bound by a plan (managed contract) and is flagged as "Zonder abonnement".
 */
final class EntitlementService implements Entitlements
{
    public function __construct(private readonly UsageMeter $usage) {}

    /**
     * @return array{
     *   plan: array{key: string, name: string}|null,
     *   subscription_status: string|null,
     *   modules: array<string, array{enabled: bool, source: string}>,
     *   limits: array<string, array{limit: int|null, used: int, source: string}>,
     * }
     */
    public function snapshot(int $organizationId, bool $withUsage = true): array
    {
        $subscription = $this->currentSubscription($organizationId);
        $plan = $subscription?->plan;
        $cancelled = $subscription?->status === SubscriptionStatus::Cancelled;

        $moduleOverrides = ModuleOverride::acrossTenants()->where('organization_id', $organizationId)->pluck('enabled', 'module');
        $limitOverrides = LimitOverride::acrossTenants()->where('organization_id', $organizationId)->get()->keyBy('limit_key');

        $modules = [];
        foreach (ModuleCatalog::keys() as $key) {
            [$enabled, $source] = match (true) {
                $moduleOverrides->has($key) => [(bool) $moduleOverrides[$key], 'override'],
                $plan === null => [true, 'no_plan'],
                $cancelled => [false, 'cancelled'],
                // A plan without a module list predates modules: it includes everything.
                default => [$plan->modules === null || in_array($key, $plan->modules, true), 'plan'],
            };
            $modules[$key] = ['enabled' => $enabled, 'source' => $source];
        }

        $used = $withUsage ? $this->usage->current($organizationId) : [];
        $limits = [];
        foreach (ModuleCatalog::limitKeys() as $key) {
            [$limit, $source] = match (true) {
                $limitOverrides->has($key) => [$limitOverrides[$key]->value, 'override'],
                $plan === null => [null, 'no_plan'],
                default => [isset($plan->limits[$key]) ? (int) $plan->limits[$key] : null, 'plan'],
            };
            $limits[$key] = ['limit' => $limit, 'used' => $used[$key] ?? 0, 'source' => $source];
        }

        return [
            'plan' => $plan === null ? null : ['key' => $plan->key, 'name' => $plan->name],
            'subscription_status' => $subscription?->status->value,
            'modules' => $modules,
            'limits' => $limits,
        ];
    }

    public function hasModule(int $organizationId, string $module): bool
    {
        if (! in_array($module, ModuleCatalog::keys(), true)) {
            throw new \InvalidArgumentException("Unknown module {$module}.");
        }

        return $this->snapshot($organizationId, false)['modules'][$module]['enabled'];
    }

    public function ensureModule(int $organizationId, string $module): void
    {
        if (! $this->hasModule($organizationId, $module)) {
            throw new DomainRuleViolation(
                'module_not_in_plan',
                'De module "'.ModuleCatalog::all()[$module]['name'].'" zit niet in jullie pakket.',
                403,
                ['module' => $module],
            );
        }
    }

    public function ensureWithinLimit(int $organizationId, string $limit, int $adding = 1): void
    {
        $max = $this->snapshot($organizationId, false)['limits'][$limit]['limit'] ?? null;

        if ($max === null) {
            return;
        }

        $used = $this->usage->count($organizationId, $limit);

        if ($used + $adding > $max) {
            throw new DomainRuleViolation(
                'plan_limit_reached',
                'Jullie pakket laat maximaal '.$max.' '.mb_strtolower(ModuleCatalog::limits()[$limit]['name']).' toe.',
                403,
                ['limit' => $limit, 'max' => $max, 'used' => $used],
            );
        }
    }

    public function lockOrganization(int $organizationId): void
    {
        DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->first();
    }

    public function currentSubscription(int $organizationId): ?Subscription
    {
        return Subscription::acrossTenants()->with('plan')
            ->where('organization_id', $organizationId)->whereNull('ended_at')->first();
    }
}
