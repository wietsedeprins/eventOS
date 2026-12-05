<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\WhiteLabel\Domains\CustomDomains;
use EventOS\Modules\WhiteLabel\Domains\Hostname;
use EventOS\Modules\WhiteLabel\Domains\VerifyDomain;
use EventOS\Modules\WhiteLabel\Models\Domain;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Saas\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Custom domains of the current organization (white_label module). */
final class DomainController
{
    public function __construct(private readonly AuditLogger $audit, private readonly Entitlements $entitlements) {}

    public function index(Organization $organization): JsonResponse
    {
        Gate::authorize('view', $organization);

        return response()->json(['data' => Domain::query()->orderBy('hostname')->get()->map(fn (Domain $d) => $d->present())]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('update', $organization);
        $data = $request->validate([
            'hostname' => ['required', 'string', 'max:253'],
            'purpose' => ['required', Rule::in(Domain::PURPOSES)],
        ]);
        $hostname = Hostname::normalize($data['hostname']);

        $domain = DB::transaction(function () use ($organization, $hostname, $data): Domain {
            $this->entitlements->lockOrganization($organization->id);
            $this->entitlements->ensureModule($organization->id, Entitlements::MODULE_WHITE_LABEL);

            if (Domain::query()->where('hostname', $hostname)->exists()) {
                throw new DomainRuleViolation('domain_exists', 'Deze domeinnaam is al toegevoegd.', 409);
            }
            if (Domain::query()->count() >= Domain::MAX_PER_ORGANIZATION) {
                throw new DomainRuleViolation('domain_limit_reached', 'Je kan maximaal '.Domain::MAX_PER_ORGANIZATION.' domeinnamen toevoegen.', 403);
            }

            $domain = Domain::query()->create([
                'hostname' => $hostname,
                'purpose' => $data['purpose'],
                'status' => Domain::PENDING,
                'verification_token' => 'eventos-verify='.Str::lower(Str::random(40)),
            ]);
            $this->audit->record('white_label.domain_added', $domain, ['hostname' => $hostname, 'purpose' => $data['purpose']]);

            return $domain;
        });

        return response()->json(['data' => $domain->present()], 201);
    }

    public function verify(Organization $organization, Domain $domain, VerifyDomain $verify): JsonResponse
    {
        Gate::authorize('update', $organization);
        $this->entitlements->ensureModule($organization->id, Entitlements::MODULE_WHITE_LABEL);

        if ($domain->status === Domain::DISABLED) {
            throw new DomainRuleViolation('domain_disabled', 'Deze domeinnaam werd uitgeschakeld door EventOS.', 409, ['reason' => $domain->disabled_reason]);
        }

        return response()->json(['data' => $verify->handle($domain)->present()]);
    }

    public function destroy(Organization $organization, Domain $domain): Response
    {
        Gate::authorize('update', $organization);

        DB::transaction(function () use ($domain): void {
            $domain->delete();
            $this->audit->record('white_label.domain_removed', $domain, ['hostname' => $domain->hostname]);
        });
        CustomDomains::forget($domain->hostname);

        return response()->noContent();
    }
}
