<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Tenancy\Actions\StoreOrganizationLogo;
use EventOS\Modules\Tenancy\Http\Requests\UpdateBrandingRequest;
use EventOS\Modules\Tenancy\Http\Requests\UploadLogoRequest;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

final class BrandingController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(Organization $organization): JsonResponse
    {
        Gate::authorize('view', $organization);

        return $this->respond(Branding::query()->first());
    }

    public function update(UpdateBrandingRequest $request, Organization $organization): JsonResponse
    {
        $branding = DB::transaction(function () use ($request): Branding {
            $branding = Branding::query()->lockForUpdate()->firstOrNew();
            $original = $branding->getOriginal();
            $branding->fill($request->normalized())->save();

            if ($branding->wasChanged() || $branding->wasRecentlyCreated) {
                $this->audit->record('organization.branding_updated', $request->route('organization'), AuditLogger::diff($original, $branding));
            }

            return $branding;
        });

        return $this->respond($branding);
    }

    public function uploadLogo(UploadLogoRequest $request, Organization $organization, StoreOrganizationLogo $store): JsonResponse
    {
        $branding = DB::transaction(function () use ($request, $organization, $store): Branding {
            $branding = Branding::query()->lockForUpdate()->firstOrCreate();
            $path = $store->handle($organization, $branding, $request->file('logo'));
            $this->audit->record('organization.logo_uploaded', $organization, ['path' => $path]);

            return $branding;
        });

        return $this->respond($branding);
    }

    public function deleteLogo(Organization $organization): JsonResponse
    {
        Gate::authorize('update', $organization);

        $branding = DB::transaction(function () use ($organization): ?Branding {
            $branding = Branding::query()->lockForUpdate()->first();

            if ($branding?->logo_path !== null) {
                Storage::disk(Branding::LOGO_DISK)->delete($branding->logo_path);
                $branding->forceFill(['logo_path' => null, 'logo_updated_at' => now()])->save();
                $this->audit->record('organization.logo_removed', $organization);
            }

            return $branding;
        });

        return $this->respond($branding);
    }

    private function respond(?Branding $branding): JsonResponse
    {
        return response()->json(['data' => Branding::present($branding)]);
    }
}
