<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Http\Controllers\Admin;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\WhiteLabel\Domains\CustomDomains;
use EventOS\Modules\WhiteLabel\Models\Domain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Platform Admin: every custom domain; disable abuse, re-enable after review. Audited. */
final class AdminDomainController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['sometimes', Rule::in([Domain::PENDING, Domain::VERIFIED, Domain::FAILED, Domain::DISABLED])], 'search' => ['sometimes', 'string', 'max:100']]);

        $domains = Domain::acrossTenants()->with('organization:id,uuid,name')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('search'), fn ($q) => $q->where('hostname', 'like', '%'.addcslashes($request->string('search')->value(), '%_\\').'%'))
            ->orderBy('hostname')->limit(500)->get();

        return response()->json(['data' => $domains->map(fn (Domain $d) => $d->present() + [
            'organization' => ['id' => $d->organization->uuid, 'name' => $d->organization->name],
        ])]);
    }

    public function disable(Request $request, string $domain): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $model = Domain::acrossTenants()->with('organization')->where('uuid', $domain)->firstOrFail();

        DB::transaction(function () use ($model, $data): void {
            $model->forceFill(['status' => Domain::DISABLED, 'verified_at' => null, 'disabled_reason' => $data['reason']])->save();
            $this->audit->record('white_label.domain_disabled', $model, ['hostname' => $model->hostname, 'reason' => $data['reason']], $model->organization);
        });
        CustomDomains::forget($model->hostname);

        return response()->json(['data' => $model->present()]);
    }

    /** Back to pending: the customer verifies DNS again before it serves traffic. */
    public function enable(string $domain): JsonResponse
    {
        $model = Domain::acrossTenants()->with('organization')->where('uuid', $domain)->firstOrFail();

        DB::transaction(function () use ($model): void {
            $model->forceFill(['status' => Domain::PENDING, 'disabled_reason' => null, 'last_error' => null])->save();
            $this->audit->record('white_label.domain_enabled', $model, ['hostname' => $model->hostname], $model->organization);
        });

        return response()->json(['data' => $model->present()]);
    }
}
