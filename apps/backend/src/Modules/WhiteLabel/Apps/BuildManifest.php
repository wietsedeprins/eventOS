<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Apps;

use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Support\Presenter;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\WhiteLabel\Models\BrandedApp;
use EventOS\Modules\WhiteLabel\Models\BrandedAppRelease;

/**
 * The brand of a branded app: build-time input (manifest for the CI workflow) and runtime
 * configuration (served to the installed app). Same source, so a build and the live app
 * never disagree on what the brand is. Contains public data only: no secrets, no signing keys.
 */
final class BuildManifest
{
    public const FORMAT = 1;

    /** @return array<string, mixed> */
    public function build(BrandedApp $app): array
    {
        $runtime = $this->runtime($app);
        $latest = fn (string $platform): ?int => BrandedAppRelease::acrossTenants()->where('branded_app_id', $app->id)->where('platform', $platform)->max('build_number');

        return [
            'format' => self::FORMAT,
            'key' => $app->key,
            'app_name' => $app->app_name,
            'store_name' => $app->store_name ?? $app->app_name,
            'publisher' => $app->publisher,
            'ios' => ['bundle_id' => $app->ios_bundle_id, 'next_build_number' => ($latest('ios') ?? 0) + 1],
            'android' => ['application_id' => $app->android_application_id, 'next_build_number' => ($latest('android') ?? 0) + 1],
            'icon_url' => $runtime['branding']['app_icon_url'],
            'splash_color' => $runtime['splash_color'],
            'lock' => $runtime['lock'],
            'branding' => $runtime['branding'],
            'api_base_url' => rtrim((string) config('app.url'), '/').'/api/v1',
            'deep_link_scheme' => 'eventos-'.$app->key,
        ];
    }

    /** @return array<string, mixed> */
    public function runtime(BrandedApp $app): array
    {
        $organizationBranding = Branding::acrossTenants()->where('organization_id', $app->organization_id)->first();
        $event = $app->event;
        $settings = $event === null ? null : EventExperience::acrossTenants()->where('event_id', $event->id)->first();
        $branding = Presenter::branding($settings, $organizationBranding);
        $branding['app_icon_url'] = $app->iconUrl($organizationBranding);
        $branding['display_name'] = $app->app_name;

        return [
            'key' => $app->key,
            'app_name' => $app->app_name,
            'status' => $app->status,
            'available' => $app->status !== BrandedApp::SUSPENDED,
            'message' => $app->status === BrandedApp::SUSPENDED ? 'Deze app is tijdelijk niet beschikbaar.' : null,
            'lock' => [
                'organization' => ['id' => $app->organization->uuid, 'name' => $app->organization->name],
                'event' => $event === null ? null : ['id' => $event->uuid, 'name' => $event->name],
            ],
            'splash_color' => $app->splash_color ?? $branding['primary_color'],
            'branding' => $branding,
        ];
    }
}
