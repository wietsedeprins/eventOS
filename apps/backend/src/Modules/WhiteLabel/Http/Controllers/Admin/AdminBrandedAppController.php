<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Http\Controllers\Admin;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\WhiteLabel\Apps\BuildManifest;
use EventOS\Modules\WhiteLabel\Models\BrandedApp;
use EventOS\Modules\WhiteLabel\Models\BrandedAppRelease;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Platform Admin: the release desk for branded apps. Assigns store identifiers, moves an app
 * through its lifecycle, keeps the release register and serves the build manifest that the
 * branded-apps CI workflow consumes. Every change is audited on the customer.
 */
final class AdminBrandedAppController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['sometimes', Rule::in(array_keys(BrandedApp::TRANSITIONS))]]);

        $apps = BrandedApp::acrossTenants()->with(['organization:id,uuid,name', 'event'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->orderByRaw("FIELD(status, 'requested', 'in_progress', 'in_review', 'suspended', 'live', 'draft', 'retired')")
            ->orderBy('app_name')->limit(500)->get();
        $brandings = Branding::acrossTenants()->whereIn('organization_id', $apps->pluck('organization_id'))->get()->keyBy('organization_id');

        return response()->json(['data' => $apps->map(fn (BrandedApp $a) => $a->present($brandings[$a->organization_id] ?? null) + [
            'organization' => ['id' => $a->organization->uuid, 'name' => $a->organization->name],
        ])]);
    }

    public function show(string $app): JsonResponse
    {
        return $this->respond($this->find($app));
    }

    /** Store identifiers and publisher: set by EventOS, never by the customer. */
    public function update(Request $request, string $app): JsonResponse
    {
        $model = $this->find($app);
        $data = $request->validate([
            'ios_bundle_id' => ['sometimes', 'nullable', 'string', 'max:155', 'regex:/^[A-Za-z][A-Za-z0-9-]*(\.[A-Za-z][A-Za-z0-9-]*)+$/', Rule::unique('branded_apps', 'ios_bundle_id')->ignore($model->id)],
            'android_application_id' => ['sometimes', 'nullable', 'string', 'max:150', 'regex:/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$/', Rule::unique('branded_apps', 'android_application_id')->ignore($model->id)],
            'publisher' => ['sometimes', Rule::in(BrandedApp::PUBLISHERS)],
            'app_name' => ['sometimes', 'string', 'min:2', 'max:30', 'not_regex:/[<>\r\n]/'],
            'store_name' => ['sometimes', 'nullable', 'string', 'max:50', 'not_regex:/[<>\r\n]/'],
        ]);

        DB::transaction(function () use ($model, $data): void {
            $model->forceFill($data)->save();
            if ($model->wasChanged()) {
                $this->audit->record('white_label.app_configured', $model, $model->getChanges(), $model->organization);
            }
        });

        return $this->respond($model);
    }

    public function changeStatus(Request $request, string $app): JsonResponse
    {
        $model = $this->find($app);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(BrandedApp::TRANSITIONS))],
            'reason' => [Rule::requiredIf(in_array($request->input('status'), [BrandedApp::SUSPENDED, BrandedApp::RETIRED, BrandedApp::DRAFT], true)), 'nullable', 'string', 'max:255'],
        ]);

        if (! in_array($data['status'], BrandedApp::TRANSITIONS[$model->status], true)) {
            throw new DomainRuleViolation('invalid_status_transition', "Van {$model->status} naar {$data['status']} is niet toegelaten.", 409);
        }
        if (in_array($data['status'], [BrandedApp::IN_REVIEW, BrandedApp::LIVE], true) && ($model->ios_bundle_id === null && $model->android_application_id === null)) {
            throw new DomainRuleViolation('store_identifiers_missing', 'Stel eerst een iOS-bundle-id of Android-application-id in.', 422);
        }

        DB::transaction(function () use ($model, $data): void {
            $from = $model->status;
            $model->forceFill(['status' => $data['status'], 'status_reason' => $data['reason'] ?? null])->save();
            $this->audit->record('white_label.app_status_changed', $model, ['from' => $from, 'to' => $data['status'], 'reason' => $data['reason'] ?? null], $model->organization);
        });

        return $this->respond($model);
    }

    public function storeRelease(Request $request, string $app): JsonResponse
    {
        $model = $this->find($app);
        $data = $request->validate([
            'platform' => ['required', Rule::in(BrandedAppRelease::PLATFORMS)],
            'version' => ['required', 'string', 'regex:/^\d{1,3}\.\d{1,3}\.\d{1,4}$/'],
            'build_number' => ['required', 'integer', 'min:1', 'max:2100000000'],
            'track' => ['required', Rule::in(BrandedAppRelease::TRACKS)],
            'status' => ['sometimes', Rule::in(BrandedAppRelease::STATUSES)],
            'source_commit' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9a-f]{7,40}$/'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'ci_run_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
        ]);
        if (in_array($model->status, [BrandedApp::DRAFT, BrandedApp::REQUESTED, BrandedApp::RETIRED], true)) {
            throw new DomainRuleViolation('app_not_in_production', 'Zet de app eerst in productie (in_progress) voor je een release registreert.', 409);
        }

        /** @var User $user */
        $user = $request->user();
        $release = DB::transaction(function () use ($model, $data, $user): BrandedAppRelease {
            $latest = BrandedAppRelease::acrossTenants()->where('branded_app_id', $model->id)->where('platform', $data['platform'])->lockForUpdate()->max('build_number');
            if ($latest !== null && $data['build_number'] <= $latest) {
                throw new DomainRuleViolation('build_number_not_increasing', "Het buildnummer moet hoger zijn dan {$latest}.", 409, ['latest' => (int) $latest]);
            }

            $release = new BrandedAppRelease($data + ['status' => 'queued']);
            $release->organization_id = $model->organization_id;
            $release->branded_app_id = $model->id;
            $release->created_by_user_id = $user->id;
            $release->save();
            $this->audit->record('white_label.release_registered', $model, ['release' => $release->uuid, 'platform' => $release->platform, 'version' => $release->version, 'build' => $release->build_number, 'track' => $release->track], $model->organization);

            return $release;
        });

        return response()->json(['data' => $release->present()], 201);
    }

    public function updateRelease(Request $request, string $app, string $release): JsonResponse
    {
        $model = $this->find($app);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(BrandedAppRelease::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'ci_run_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
        ]);
        $row = BrandedAppRelease::acrossTenants()->where('branded_app_id', $model->id)->where('uuid', $release)->firstOrFail();

        DB::transaction(function () use ($model, $row, $data): void {
            $from = $row->status;
            $row->fill($data)->save();
            if ($row->wasChanged()) {
                $this->audit->record('white_label.release_updated', $model, ['release' => $row->uuid, 'from' => $from] + $row->getChanges(), $model->organization);
            }
        });

        return response()->json(['data' => $row->present()]);
    }

    /** Input of apps/visitor-app/tools/apply_brand.dart (docs/BRANDED-APPS.md §4). */
    public function manifest(string $app, BuildManifest $manifest): JsonResponse
    {
        return response()->json(['data' => $manifest->build($this->find($app))]);
    }

    private function find(string $uuid): BrandedApp
    {
        return BrandedApp::acrossTenants()->with(['organization', 'event', 'releases'])->where('uuid', $uuid)->firstOrFail();
    }

    private function respond(BrandedApp $app): JsonResponse
    {
        $app->load('releases');
        $branding = Branding::acrossTenants()->where('organization_id', $app->organization_id)->first();

        return response()->json(['data' => $app->present($branding, true) + [
            'organization' => ['id' => $app->organization->uuid, 'name' => $app->organization->name],
        ]]);
    }
}
