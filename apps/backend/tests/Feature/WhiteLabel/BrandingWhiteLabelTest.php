<?php

namespace Tests\Feature\WhiteLabel;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Notifications\InvitationNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/** Typography, welcome screen, app icon and e-mail branding (docs/WHITE-LABEL.md). */
class BrandingWhiteLabelTest extends WhiteLabelTestCase
{
    public function test_white_label_fields_need_the_module_but_colours_do_not(): void
    {
        $org = $this->organization();
        $admin = $this->member($org);
        $this->withModules($org, []);
        $url = $this->orgUrl($org, 'branding');

        $this->actingAsUser($admin)->patchJson($url, ['primary_color' => '#112233'])->assertOk();
        $this->patchJson($url, ['font_family' => 'inter'])
            ->assertForbidden()->assertJsonPath('code', 'module_not_in_plan')->assertJsonPath('module', 'white_label');
        $this->patchJson($url, ['email_footer' => 'Rockfest vzw'])->assertForbidden();
        $this->postJson($this->orgUrl($org, 'branding/app-icon'), ['image' => $this->image(1024, 1024)])->assertForbidden();

        // Sending the unchanged default along with a colour is not a white-label change.
        $this->patchJson($url, ['primary_color' => '#223344', 'font_family' => 'system'])->assertOk();
        $this->assertSame('system', Branding::acrossTenants()->where('organization_id', $org->id)->value('font_family'));
    }

    public function test_typography_welcome_and_email_are_stored_and_presented(): void
    {
        $org = $this->organization();
        $admin = $this->member($org);
        $staff = $this->member($org, SystemRoles::STAFF);

        $this->actingAsUser($admin)->patchJson($this->orgUrl($org, 'branding'), [
            'font_family' => 'montserrat', 'heading_font_family' => 'playfair_display',
            'welcome_title' => ['nl' => '  Welkom op Rockfest ', 'en' => 'Welcome', 'fr' => ''],
            'welcome_text' => ['nl' => 'Veel plezier!'],
            'email_sender_name' => 'Rockfest', 'email_reply_to' => 'info@rockfest.example', 'email_footer' => "Rockfest vzw\nGent",
        ])->assertOk()
            ->assertJsonPath('data.typography.font_family', 'montserrat')
            ->assertJsonPath('data.typography.heading_font_family', 'playfair_display')
            ->assertJsonPath('data.typography.heading_css', '"Playfair Display", ui-serif, Georgia, serif')
            ->assertJsonPath('data.welcome.title', ['nl' => 'Welkom op Rockfest', 'en' => 'Welcome'])
            ->assertJsonPath('data.email.reply_to', 'info@rockfest.example');

        // Members see the public branding, never the e-mail settings.
        $this->actingAsUser($staff)->getJson($this->orgUrl($org, 'branding'))
            ->assertOk()->assertJsonPath('data.typography.font_family', 'montserrat')->assertJsonMissingPath('data.email');
    }

    public function test_unknown_fonts_and_header_injection_are_refused(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $url = $this->orgUrl($org, 'branding');

        $this->patchJson($url, ['font_family' => 'Comic Sans; } body { display:none'])->assertUnprocessable();
        $this->patchJson($url, ['email_sender_name' => "Rockfest\r\nBcc: victim@example.com"])->assertUnprocessable();
        $this->patchJson($url, ['email_reply_to' => 'not-an-address'])->assertUnprocessable();
        $this->patchJson($url, ['welcome_title' => ['xx' => 'Hallo']])->assertUnprocessable();
    }

    public function test_app_icon_must_be_square_and_is_stored_flattened_at_1024(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $url = $this->orgUrl($org, 'branding/app-icon');

        $this->postJson($url, ['image' => $this->image(1200, 800)])->assertUnprocessable();
        $this->postJson($url, ['image' => $this->image(512, 512)])->assertUnprocessable();

        $response = $this->postJson($url, ['image' => $this->image(2048, 2048)])->assertOk();
        $path = Branding::acrossTenants()->where('organization_id', $org->id)->value('app_icon_path');
        $this->assertStringStartsWith("tenants/{$org->uuid}/branding/app-icon-", $path);
        $this->assertNotNull($response->json('data.app_icon_url'));

        $stored = imagecreatefromstring(Storage::disk('public')->get($path));
        $this->assertSame([1024, 1024], [imagesx($stored), imagesy($stored)]);
        // Flattened: store icons may not be transparent.
        $this->assertSame(0, (imagecolorat($stored, 10, 10) >> 24) & 0x7F);

        $this->deleteJson($url)->assertOk()->assertJsonPath('data.app_icon_url', null);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_event_branding_overrides_fonts_and_welcome_and_falls_back_to_the_organization(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $event = $this->event($org, [], EventStatus::Published);
        $this->patchJson($this->orgUrl($org, 'branding'), ['font_family' => 'lato', 'welcome_title' => ['nl' => 'Welkom bij de organisatie']])->assertOk();

        $settings = $this->orgUrl($org, "events/{$event->uuid}/experience");
        $this->getJson($settings)->assertOk()
            ->assertJsonPath('data.branding.typography.font_family', 'lato')
            ->assertJsonPath('data.branding.welcome.title', ['nl' => 'Welkom bij de organisatie']);

        $this->patchJson($settings, ['heading_font_family' => 'merriweather', 'welcome_title' => ['nl' => 'Welkom op het festival']])->assertOk()
            ->assertJsonPath('data.branding.typography.font_family', 'lato')
            ->assertJsonPath('data.branding.typography.heading_font_family', 'merriweather')
            ->assertJsonPath('data.branding.welcome.title', ['nl' => 'Welkom op het festival'])
            ->assertJsonPath('data.event_branding.heading_font_family', 'merriweather');

        // The visitor app's offline bundle carries the effective branding.
        $this->getJson("/api/v1/public/events/{$event->uuid}/content")->assertOk()
            ->assertJsonPath('data.branding.welcome.title.nl', 'Welkom op het festival')
            ->assertJsonPath('data.branding.typography.heading_font_family', 'merriweather');
    }

    public function test_event_fonts_need_the_white_label_module(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $this->withModules($org, ['experience']);
        $event = $this->event($org);
        $settings = $this->orgUrl($org, "events/{$event->uuid}/experience");

        $this->patchJson($settings, ['primary_color' => '#AA0000'])->assertOk();
        $this->patchJson($settings, ['font_family' => 'inter'])->assertForbidden()->assertJsonPath('module', 'white_label');
        $this->postJson($settings.'/welcome-image', ['image' => $this->image(800, 600)])->assertForbidden();
    }

    public function test_invitation_mail_carries_the_brand_but_keeps_the_platform_address(): void
    {
        Notification::fake();
        $org = $this->organization(attributes: ['name' => 'Rockfest vzw']);
        $this->actingAsUser($this->member($org));
        $this->patchJson($this->orgUrl($org, 'branding'), [
            'display_name' => 'Rockfest', 'primary_color' => '#C81E1E',
            'email_sender_name' => 'Rockfest Team', 'email_reply_to' => 'crew@rockfest.example', 'email_footer' => 'Rockfest vzw, Gent',
        ])->assertOk();

        $this->postJson($this->orgUrl($org, 'invitations'), ['email' => 'new@example.com', 'role' => SystemRoles::STAFF])->assertCreated();

        Notification::assertSentOnDemand(InvitationNotification::class, function (InvitationNotification $n) {
            $mail = $n->toMail(new \stdClass);
            $html = (string) $mail->render();

            return $mail->from === [config('mail.from.address'), 'Rockfest Team']
                && $mail->replyTo === [['crew@rockfest.example', 'Rockfest Team']]
                && str_contains($html, 'Rockfest vzw, Gent')
                && str_contains($html, '#C81E1E');
        });
    }

    public function test_without_the_module_stored_email_settings_are_not_applied(): void
    {
        Notification::fake();
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $this->patchJson($this->orgUrl($org, 'branding'), ['email_sender_name' => 'Rockfest Team', 'email_footer' => 'Geheime voettekst'])->assertOk();
        $this->withModules($org, []);

        $this->postJson($this->orgUrl($org, 'invitations'), ['email' => 'new@example.com', 'role' => SystemRoles::STAFF])->assertCreated();

        Notification::assertSentOnDemand(InvitationNotification::class, function (InvitationNotification $n) {
            $mail = $n->toMail(new \stdClass);

            return $mail->from === [] && ! str_contains((string) $mail->render(), 'Geheime voettekst');
        });
    }
}
