<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\WhiteLabel\Models\BrandedApp;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Media\SafeImage;
use EventOS\Shared\Saas\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Branded visitor apps of the current organization (branded_app module). The organizer
 * describes the app and requests it; bundle ids, builds and store releases are done by
 * EventOS (Platform Admin), see docs/BRANDED-APPS.md.
 */
final class BrandedAppController
{
    private const HEX = 'regex:/^#[0-9a-fA-F]{6}$/';

    public function __construct(private readonly AuditLogger $audit, private readonly Entitlements $entitlements) {}

    public function index(Organization $organization): JsonResponse
    {
        Gate::authorize('view', $organization);
        $branding = Branding::query()->first();

        return response()->json(['data' => BrandedApp::query()->with('event')->orderBy('app_name')->get()
            ->map(fn (BrandedApp $a) => $a->present($branding))]);
    }

    public function show(Organization $organization, BrandedApp $brandedApp): JsonResponse
    {
        Gate::authorize('view', $organization);

        return $this->respond($brandedApp);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('update', $organization);
        $data = $this->validated($request, true);

        $app = DB::transaction(function () use ($organization, $data): BrandedApp {
            $this->entitlements->lockOrganization($organization->id);
            $this->entitlements->ensureModule($organization->id, Entitlements::MODULE_BRANDED_APP);

            $app = BrandedApp::query()->create($data + [
                'key' => $this->uniqueKey($data['app_name']),
                'publisher' => $data['publisher'] ?? 'eventos',
                'status' => BrandedApp::DRAFT,
            ]);
            $this->audit->record('white_label.app_created', $app, ['app_name' => $app->app_name]);

            return $app;
        });

        return $this->respond($app, 201);
    }

    public function update(Request $request, Organization $organization, BrandedApp $brandedApp): JsonResponse
    {
        Gate::authorize('update', $organization);
        $this->ensureDraft($brandedApp);
        $data = $this->validated($request, false);

        DB::transaction(function () use ($brandedApp, $data): void {
            $brandedApp->fill($data)->save();
            if ($brandedApp->wasChanged()) {
                $this->audit->record('white_label.app_updated', $brandedApp, array_keys($brandedApp->getChanges()));
            }
        });

        return $this->respond($brandedApp);
    }

    /** Hand the app to EventOS for building and publishing. */
    public function submit(Request $request, Organization $organization, BrandedApp $brandedApp): JsonResponse
    {
        Gate::authorize('update', $organization);
        $this->entitlements->ensureModule($organization->id, Entitlements::MODULE_BRANDED_APP);
        $this->ensureDraft($brandedApp);

        if ($brandedApp->iconUrl(Branding::query()->first()) === null) {
            throw new DomainRuleViolation('app_icon_missing', 'Voeg eerst een app-icoon toe (aan de app of in de branding van je organisatie).', 422);
        }

        /** @var User $user */
        $user = $request->user();
        DB::transaction(function () use ($brandedApp, $user): void {
            $brandedApp->forceFill(['status' => BrandedApp::REQUESTED, 'requested_at' => now(), 'requested_by_user_id' => $user->id, 'status_reason' => null])->save();
            $this->audit->record('white_label.app_requested', $brandedApp, ['key' => $brandedApp->key]);
        });

        return $this->respond($brandedApp);
    }

    public function uploadIcon(Request $request, Organization $organization, BrandedApp $brandedApp): JsonResponse
    {
        Gate::authorize('update', $organization);
        $this->ensureDraft($brandedApp);
        $request->validate(['image' => ['required', 'file', 'max:4096', 'mimes:png,jpg,jpeg,webp']]);

        $png = SafeImage::png($request->file('image'), 1024, 1024, '#FFFFFF');
        $path = "tenants/{$organization->uuid}/apps/{$brandedApp->uuid}/icon-".Str::lower(Str::random(32)).'.png';
        Storage::disk(Branding::LOGO_DISK)->put($path, $png, ['visibility' => 'public']);
        $previous = $brandedApp->icon_path;

        DB::transaction(function () use ($brandedApp, $path): void {
            $brandedApp->forceFill(['icon_path' => $path])->save();
            $this->audit->record('white_label.app_icon_uploaded', $brandedApp);
        });
        if ($previous !== null) {
            Storage::disk(Branding::LOGO_DISK)->delete($previous);
        }

        return $this->respond($brandedApp);
    }

    public function destroy(Organization $organization, BrandedApp $brandedApp): Response
    {
        Gate::authorize('update', $organization);
        $this->ensureDraft($brandedApp);

        DB::transaction(function () use ($brandedApp): void {
            $brandedApp->delete();
            $this->audit->record('white_label.app_deleted', $brandedApp, ['key' => $brandedApp->key]);
        });
        if ($brandedApp->icon_path !== null) {
            Storage::disk(Branding::LOGO_DISK)->delete($brandedApp->icon_path);
        }

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'app_name' => [$required, 'string', 'min:2', 'max:30', 'not_regex:/[<>\r\n]/'],
            'store_name' => ['sometimes', 'nullable', 'string', 'max:50', 'not_regex:/[<>\r\n]/'],
            'event_id' => ['sometimes', 'nullable', 'uuid'],
            'publisher' => ['sometimes', Rule::in(BrandedApp::PUBLISHERS)],
            'splash_color' => ['sometimes', 'nullable', self::HEX],
        ]);

        if (array_key_exists('event_id', $data)) {
            // Tenant-scoped: an event of another organization is simply not found.
            $data['event_id'] = $data['event_id'] === null ? null
                : (Event::query()->where('uuid', $data['event_id'])->value('id') ?? throw new DomainRuleViolation('event_not_found', 'Dit evenement bestaat niet.', 422));
        }
        if (isset($data['splash_color'])) {
            $data['splash_color'] = strtoupper($data['splash_color']);
        }
        foreach (['app_name', 'store_name'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }

        return $data;
    }

    private function ensureDraft(BrandedApp $app): void
    {
        if ($app->status !== BrandedApp::DRAFT) {
            throw new DomainRuleViolation('app_not_editable', 'Deze app werd al aangevraagd. Neem contact op met EventOS om ze te wijzigen.', 409);
        }
    }

    /** Globally unique build flavour name, derived from the app name. */
    private function uniqueKey(string $name): string
    {
        $base = Str::limit(trim((string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($name)))), 24, '') ?: 'app';
        $base = preg_match('/^[a-z]/', $base) ? $base : 'app'.$base;
        $key = $base;
        while (BrandedApp::acrossTenants()->where('key', $key)->exists()) {
            $key = $base.Str::lower(Str::random(4));
        }

        return $key;
    }

    private function respond(BrandedApp $app, int $status = 200): JsonResponse
    {
        $app->load('event', 'releases');

        return response()->json(['data' => $app->present(Branding::query()->first(), true)], $status);
    }
}
