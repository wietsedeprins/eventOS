<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Tenancy\Actions\StoreOrganizationLogo;
use EventOS\Modules\Tenancy\Http\Requests\UpdateBrandingRequest;
use EventOS\Modules\Tenancy\Http\Requests\UploadLogoRequest;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Media\SafeImage;
use EventOS\Shared\Saas\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * White-label branding of the current organization. Logo, colours and display name are part
 * of every plan; typography, welcome screen, app icon and e-mail branding need white_label.
 */
final class BrandingController
{
    /** Extra images: kind => [column, max edge, square minimum, flatten]. */
    private const IMAGES = [
        'app-icon' => ['app_icon_path', 1024, 1024, '#FFFFFF'],
        'welcome-image' => ['welcome_image_path', 1600, null, null],
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Entitlements $entitlements,
    ) {}

    public function show(Organization $organization): JsonResponse
    {
        Gate::authorize('view', $organization);

        $branding = Branding::query()->first();

        // E-mail settings are for those who manage the branding; every member sees the public shape.
        return Gate::allows('update', $organization)
            ? $this->respond($branding)
            : response()->json(['data' => Branding::present($branding)]);
    }

    public function update(UpdateBrandingRequest $request, Organization $organization): JsonResponse
    {
        $branding = DB::transaction(function () use ($request, $organization): Branding {
            $branding = Branding::query()->lockForUpdate()->firstOrNew();
            $original = $branding->getOriginal();
            $branding->fill($request->normalized());

            if (array_intersect(array_keys($branding->getDirty()), Branding::WHITE_LABEL_FIELDS) !== []) {
                $this->entitlements->ensureModule($organization->id, Entitlements::MODULE_WHITE_LABEL);
            }

            $branding->save();

            if ($branding->wasChanged() || $branding->wasRecentlyCreated) {
                $this->audit->record('organization.branding_updated', $organization, AuditLogger::diff($original, $branding));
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

    /** POST branding/app-icon | branding/welcome-image */
    public function uploadImage(Request $request, Organization $organization, string $kind): JsonResponse
    {
        Gate::authorize('update', $organization);
        [$column, $maxEdge, $squareMin, $flatten] = self::IMAGES[$kind] ?? throw new NotFoundHttpException;
        $this->entitlements->ensureModule($organization->id, Entitlements::MODULE_WHITE_LABEL);
        $request->validate(['image' => ['required', 'file', 'max:4096', 'mimes:png,jpg,jpeg,webp']]);

        $png = SafeImage::png($request->file('image'), $maxEdge, $squareMin, $flatten);
        $path = "tenants/{$organization->uuid}/branding/{$kind}-".Str::lower(Str::random(32)).'.png';
        Storage::disk(Branding::LOGO_DISK)->put($path, $png, ['visibility' => 'public']);

        [$branding, $previous] = DB::transaction(function () use ($organization, $column, $path, $kind): array {
            $branding = Branding::query()->lockForUpdate()->firstOrCreate();
            $previous = $branding->{$column};
            $branding->forceFill([$column => $path] + ($kind === 'app-icon' ? ['app_icon_updated_at' => now()] : []))->save();
            $this->audit->record("organization.{$kind}_uploaded", $organization, ['path' => $path]);

            return [$branding, $previous];
        });

        if ($previous !== null) {
            Storage::disk(Branding::LOGO_DISK)->delete($previous);
        }

        return $this->respond($branding);
    }

    public function deleteImage(Organization $organization, string $kind): JsonResponse
    {
        Gate::authorize('update', $organization);
        [$column] = self::IMAGES[$kind] ?? throw new NotFoundHttpException;

        $branding = DB::transaction(function () use ($organization, $column, $kind): ?Branding {
            $branding = Branding::query()->lockForUpdate()->first();

            if ($branding?->{$column} !== null) {
                Storage::disk(Branding::LOGO_DISK)->delete($branding->{$column});
                $branding->forceFill([$column => null])->save();
                $this->audit->record("organization.{$kind}_removed", $organization);
            }

            return $branding;
        });

        return $this->respond($branding);
    }

    private function respond(?Branding $branding): JsonResponse
    {
        return response()->json(['data' => Branding::presentForManagers($branding)]);
    }
}
