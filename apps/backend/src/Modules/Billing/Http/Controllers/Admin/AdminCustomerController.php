<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers\Admin;

use EventOS\Modules\Billing\Http\Resources\InvoiceDraftResource;
use EventOS\Modules\Billing\Http\Resources\SubscriptionResource;
use EventOS\Modules\Billing\Models\InvoiceDraft;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Billing\Saas\CustomerStatus;
use EventOS\Modules\Billing\Saas\EntitlementService;
use EventOS\Modules\Billing\Saas\ModuleCatalog;
use EventOS\Modules\Billing\Saas\UsageReport;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Platform Admin boundary: the customers of EventOS with their commercial state.
 * Cross-tenant by design; protected by the platform.admin middleware.
 */
final class AdminCustomerController
{
    private const SORTS = ['name', 'created_at', 'mrr', 'volume_30d'];

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::enum(CustomerStatus::class)],
            'plan' => ['sometimes', 'string', 'max:64'],
            'search' => ['sometimes', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(self::SORTS)],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $status = CustomerStatus::sqlExpression();
        $since = now('UTC')->subDays(30)->toDateString();

        $query = $this->base()
            ->selectRaw("organizations.id, organizations.uuid, organizations.name, organizations.slug, organizations.status as organization_status,
                organizations.country, organizations.default_currency, organizations.created_at,
                plans.key as plan_key, plans.name as plan_name, plans.price_monthly, plans.currency as plan_currency,
                cs.status as subscription_status, cs.trial_ends_at, ({$status}) as customer_status,
                CASE WHEN cs.status IN ('active', 'past_due') AND organizations.status = 'active' THEN plans.price_monthly ELSE 0 END as mrr,
                (select count(*) from organization_user m where m.organization_id = organizations.id) as members,
                (select count(*) from events e where e.organization_id = organizations.id and e.deleted_at is null and e.status not in ('archived', 'cancelled')) as events,
                (select count(*) from events e where e.organization_id = organizations.id and e.deleted_at is null and e.status = 'live') as events_live,
                (select coalesce(sum(u.sales_volume), 0) from organization_usage_daily u where u.organization_id = organizations.id and u.day >= ?) as volume_30d", [$since])
            ->when($request->filled('status'), fn (Builder $q) => $q->whereRaw("({$status}) = ?", [$request->string('status')->value()]))
            ->when($request->filled('plan'), fn (Builder $q) => $q->where('plans.key', $request->string('plan')->value()))
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->where(fn (Builder $q) => $q->where('organizations.name', 'like', $term)->orWhere('organizations.slug', 'like', $term)->orWhere('organizations.legal_name', 'like', $term));
            });

        $sort = $request->string('sort', 'created_at')->value();
        $page = $query->orderBy($sort, $request->string('direction', $sort === 'name' ? 'asc' : 'desc')->value())
            ->orderByDesc('organizations.id')
            ->paginate(min((int) $request->integer('limit', 50), 200));

        $counts = $this->base()->selectRaw("({$status}) as s, count(*) as n")->groupBy('s')->pluck('n', 's');

        return response()->json([
            'data' => collect($page->items())->map(fn ($row) => [
                'id' => $row->uuid,
                'name' => $row->name,
                'slug' => $row->slug,
                'country' => $row->country,
                'organization_status' => $row->organization_status,
                'customer_status' => $row->customer_status,
                'plan' => $row->plan_key === null ? null : ['key' => $row->plan_key, 'name' => $row->plan_name],
                'subscription_status' => $row->subscription_status,
                'trial_ends_at' => $row->trial_ends_at === null ? null : \Illuminate\Support\Carbon::parse($row->trial_ends_at)->toIso8601ZuluString(),
                'mrr' => ['amount' => (int) $row->mrr, 'currency' => $row->plan_currency ?? 'EUR'],
                'usage' => ['members' => (int) $row->members, 'events' => (int) $row->events, 'events_live' => (int) $row->events_live],
                'volume_30d' => ['amount' => (int) $row->volume_30d, 'currency' => $row->default_currency],
                'created_at' => \Illuminate\Support\Carbon::parse($row->created_at)->toIso8601ZuluString(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'status_counts' => collect(CustomerStatus::cases())->mapWithKeys(fn (CustomerStatus $c) => [$c->value => (int) ($counts[$c->value] ?? 0)]),
            ],
        ]);
    }

    public function show(Request $request, Organization $organization, EntitlementService $entitlements, UsageReport $usage): JsonResponse
    {
        $subscription = $entitlements->currentSubscription($organization->id);
        $snapshot = $entitlements->snapshot($organization->id);
        $catalog = ModuleCatalog::all();
        $limitCatalog = ModuleCatalog::limits();
        $branding = Branding::acrossTenants()->where('organization_id', $organization->id)->first();

        $history = Subscription::acrossTenants()->with('plan')->where('organization_id', $organization->id)->orderByDesc('id')->limit(50)->get();
        $drafts = InvoiceDraft::acrossTenants()->with('lines')->where('organization_id', $organization->id)->orderByDesc('period')->orderByDesc('id')->limit(24)->get();
        $approved = $drafts->where('status', InvoiceDraft::APPROVED);

        return response()->json(['data' => [
            'id' => $organization->uuid,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'legal_name' => $organization->legal_name,
            'vat_number' => $organization->vat_number,
            'country' => $organization->country,
            'default_currency' => $organization->default_currency,
            'organization_status' => $organization->status->value,
            'status_reason' => $organization->status_reason,
            'customer_status' => CustomerStatus::resolve($organization->status, $subscription?->status)->value,
            'created_at' => $organization->created_at->toIso8601ZuluString(),
            'branding' => Branding::present($branding),
            'subscription' => $subscription === null ? null : SubscriptionResource::make($subscription)->resolve($request) + [
                'status_reason' => $subscription->status_reason,
                'status_changed_at' => $subscription->status_changed_at?->toIso8601ZuluString(),
            ],
            'subscription_history' => SubscriptionResource::collection($history)->resolve($request),
            'modules' => collect($snapshot['modules'])->map(fn ($m, $key) => ['key' => $key] + $catalog[$key] + $m)->values(),
            'limits' => collect($snapshot['limits'])->map(fn ($l, $key) => ['key' => $key, 'name' => $limitCatalog[$key]['name']] + $l)->values(),
            'usage' => $usage->build($organization->id, 30),
            'billing' => [
                'drafts' => InvoiceDraftResource::collection($drafts)->resolve($request),
                'approved_total_12m' => (int) $approved->where('period', '>=', now()->subMonths(12)->format('Y-m'))->sum('total'),
            ],
        ]]);
    }

    /** Organizations with their current subscription (cs) and its plan. */
    private function base(): Builder
    {
        return DB::table('organizations')
            ->leftJoin('subscriptions as cs', fn ($j) => $j->on('cs.organization_id', '=', 'organizations.id')->whereNull('cs.ended_at'))
            ->leftJoin('plans', 'plans.id', '=', 'cs.plan_id');
    }
}
