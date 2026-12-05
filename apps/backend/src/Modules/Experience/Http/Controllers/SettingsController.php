<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Http\Controllers;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Support\ExperienceImage;
use EventOS\Modules\Experience\Support\Presenter;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Branding\Typography;
use EventOS\Shared\Saas\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** App settings per event: languages, event branding, contact details. */
final class SettingsController extends ExperienceController
{
    private const HEX = 'regex:/^#[0-9a-fA-F]{6}$/';

    /** Fields that need the white_label module (colours and logo are in every plan). */
    private const WHITE_LABEL_FIELDS = ['font_family', 'heading_font_family', 'welcome_title', 'welcome_text'];

    public function show(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('view', $event);

        return response()->json(['data' => Presenter::settings($this->settings($event), $organization->branding)]);
    }

    public function update(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $data = $request->validate([
            'locales' => ['sometimes', 'array', 'min:1', 'max:4'],
            'locales.*' => ['string', 'distinct', Rule::in(EventExperience::SUPPORTED_LOCALES)],
            'default_locale' => ['sometimes', 'string', Rule::in(EventExperience::SUPPORTED_LOCALES)],
            'primary_color' => ['sometimes', 'nullable', self::HEX],
            'accent_color' => ['sometimes', 'nullable', self::HEX],
            'font_family' => ['sometimes', 'nullable', 'string', Rule::in(Typography::keys())],
            'heading_font_family' => ['sometimes', 'nullable', 'string', Rule::in(Typography::keys())],
            'welcome_title' => ['sometimes', 'nullable', 'array:nl,en,fr,de'],
            'welcome_title.*' => ['nullable', 'string', 'max:80'],
            'welcome_text' => ['sometimes', 'nullable', 'array:nl,en,fr,de'],
            'welcome_text.*' => ['nullable', 'string', 'max:500'],
            'contact' => ['sometimes', 'array'],
            'contact.email' => ['nullable', 'email:rfc', 'max:160'],
            'contact.phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9 +().\/-]+$/'],
            'contact.emergency_phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9 +().\/-]+$/'],
            'contact.website' => ['nullable', 'url:https', 'max:255'],
            'contact.address' => ['nullable', 'string', 'max:255'],
            'contact.hours' => ['nullable', 'string', 'max:255'],
            'contact.socials' => ['nullable', 'array:instagram,facebook,tiktok,x,youtube'],
            'contact.socials.*' => ['nullable', 'url:https', 'max:255'],
        ]);

        $settings = $this->settings($event);
        $locales = array_values(array_unique($data['locales'] ?? $settings->locales));
        $default = $data['default_locale'] ?? $settings->default_locale;
        if (! in_array($default, $locales, true)) {
            return response()->json([
                'message' => 'De standaardtaal moet een van de ingeschakelde talen zijn.',
                'errors' => ['default_locale' => ['De standaardtaal moet een van de ingeschakelde talen zijn.']],
            ], 422);
        }

        DB::transaction(function () use ($settings, $data, $locales, $default, $event, $request, $organization): void {
            $changes = ['locales' => $locales, 'default_locale' => $default];
            foreach (['primary_color', 'accent_color'] as $color) {
                if (array_key_exists($color, $data)) {
                    $changes[$color] = $data[$color] !== null ? strtoupper($data[$color]) : null;
                }
            }
            foreach (['font_family', 'heading_font_family'] as $font) {
                if (array_key_exists($font, $data)) {
                    $changes[$font] = $data[$font];
                }
            }
            foreach (['welcome_title', 'welcome_text'] as $field) {
                if (array_key_exists($field, $data)) {
                    $clean = array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : null, $data[$field] ?? []), fn ($v) => $v !== null && $v !== '');
                    $changes[$field] = $clean === [] ? null : $clean;
                }
            }
            if (array_key_exists('contact', $data)) {
                $contact = array_filter($data['contact'], fn ($v) => $v !== null && $v !== '');
                if (isset($contact['socials'])) {
                    $contact['socials'] = array_filter($contact['socials'], fn ($v) => $v !== null && $v !== '');
                }
                $changes['contact'] = $contact;
            }
            foreach (self::WHITE_LABEL_FIELDS as $field) {
                if (array_key_exists($field, $changes) && $changes[$field] != $settings->{$field}) {
                    app(Entitlements::class)->ensureModule($organization->id, Entitlements::MODULE_WHITE_LABEL);
                    break;
                }
            }
            $settings->update($changes);
            EventExperience::bump($event);
            $this->audit->record('experience.settings_updated', $event, array_keys($data), null, $this->user($request));
        });

        return response()->json(['data' => Presenter::settings($settings->refresh(), $organization->branding)]);
    }

    public function uploadLogo(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $request->validate(['logo' => ['required', 'file', 'max:4096']]);
        $settings = $this->settings($event);
        $path = ExperienceImage::store($event, $request->file('logo'), 'logo', 512);
        $previous = $settings->logo_path;
        DB::transaction(function () use ($settings, $path, $event, $request): void {
            $settings->update(['logo_path' => $path]);
            EventExperience::bump($event);
            $this->audit->record('experience.logo_updated', $event, [], null, $this->user($request));
        });
        ExperienceImage::delete($previous);

        return response()->json(['data' => Presenter::settings($settings->refresh(), $organization->branding)]);
    }

    public function deleteLogo(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $settings = $this->settings($event);
        $previous = $settings->logo_path;
        DB::transaction(function () use ($settings, $event, $request): void {
            $settings->update(['logo_path' => null]);
            EventExperience::bump($event);
            $this->audit->record('experience.logo_removed', $event, [], null, $this->user($request));
        });
        ExperienceImage::delete($previous);

        return response()->json(['data' => Presenter::settings($settings->refresh(), $organization->branding)]);
    }

    public function uploadWelcomeImage(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        app(Entitlements::class)->ensureModule($organization->id, Entitlements::MODULE_WHITE_LABEL);
        $request->validate(['image' => ['required', 'file', 'max:4096']]);
        $settings = $this->settings($event);
        $path = ExperienceImage::store($event, $request->file('image'), 'welcome', 1600);
        $previous = $settings->welcome_image_path;
        DB::transaction(function () use ($settings, $path, $event, $request): void {
            $settings->update(['welcome_image_path' => $path]);
            EventExperience::bump($event);
            $this->audit->record('experience.welcome_image_updated', $event, [], null, $this->user($request));
        });
        ExperienceImage::delete($previous);

        return response()->json(['data' => Presenter::settings($settings->refresh(), $organization->branding)]);
    }

    public function deleteWelcomeImage(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $settings = $this->settings($event);
        $previous = $settings->welcome_image_path;
        DB::transaction(function () use ($settings, $event, $request): void {
            $settings->update(['welcome_image_path' => null]);
            EventExperience::bump($event);
            $this->audit->record('experience.welcome_image_removed', $event, [], null, $this->user($request));
        });
        ExperienceImage::delete($previous);

        return response()->json(['data' => Presenter::settings($settings->refresh(), $organization->branding)]);
    }
}
