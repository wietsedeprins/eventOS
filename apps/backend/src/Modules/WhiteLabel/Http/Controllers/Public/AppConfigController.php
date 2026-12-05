<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Http\Controllers\Public;

use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\WhiteLabel\Apps\BuildManifest;
use EventOS\Modules\WhiteLabel\Domains\CustomDomains;
use EventOS\Modules\WhiteLabel\Models\BrandedApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public configuration of a brand, so a client knows how to look before anyone logs in:
 *  - by host: the portal or visitor web opened on a customer's verified domain;
 *  - by app key: a branded app asking for its (current) brand and lock.
 * Public branding only; never e-mail settings, members or anything else of the customer.
 */
final class AppConfigController
{
    public function host(Request $request): JsonResponse
    {
        $data = $request->validate(['host' => ['sometimes', 'string', 'max:253']]);
        $found = CustomDomains::find($data['host'] ?? $request->getHost());
        $organization = $found === null ? null : Organization::query()->whereKey($found['organization_id'])->where('status', OrganizationStatus::Active)->first();

        if ($organization === null) {
            return response()->json(['data' => ['mode' => 'central', 'organization' => null, 'branding' => null]])
                ->header('Cache-Control', 'public, max-age=60');
        }

        return response()->json(['data' => [
            'mode' => 'organization',
            'purpose' => $found['purpose'],
            'organization' => ['id' => $organization->uuid, 'name' => $organization->name],
            'branding' => Branding::present(Branding::acrossTenants()->where('organization_id', $organization->id)->first()),
        ]])->header('Cache-Control', 'public, max-age=60');
    }

    public function app(string $key, BuildManifest $manifest): JsonResponse
    {
        $app = BrandedApp::acrossTenants()->with(['organization', 'event'])
            ->where('key', $key)
            ->whereIn('status', BrandedApp::SERVED)
            ->whereHas('organization', fn ($q) => $q->where('status', '!=', OrganizationStatus::Closed))
            ->firstOrFail();

        return response()->json(['data' => $manifest->runtime($app)])->header('Cache-Control', 'public, max-age=300');
    }
}
