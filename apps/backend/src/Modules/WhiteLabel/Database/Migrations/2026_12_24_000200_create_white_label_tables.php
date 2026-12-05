<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * White-label (docs/WHITE-LABEL.md): typography, welcome screen, app icon and e-mail branding
 * per organization and per event; custom domains; branded visitor apps and their releases.
 * Only structured, validated values: never free HTML, CSS or SVG.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_brandings', function (Blueprint $table): void {
            $table->string('font_family', 32)->default('system')->after('accent_color');
            $table->string('heading_font_family', 32)->nullable()->after('font_family');
            $table->json('welcome_title')->nullable()->after('logo_updated_at');   // {"nl": "...", "en": "..."}
            $table->json('welcome_text')->nullable()->after('welcome_title');
            $table->string('welcome_image_path')->nullable()->after('welcome_text');
            $table->string('app_icon_path')->nullable()->after('welcome_image_path');
            $table->timestamp('app_icon_updated_at')->nullable()->after('app_icon_path');
            $table->string('email_sender_name', 80)->nullable()->after('app_icon_updated_at');
            $table->string('email_reply_to', 160)->nullable()->after('email_sender_name');
            $table->string('email_footer', 500)->nullable()->after('email_reply_to');
        });

        Schema::table('event_experiences', function (Blueprint $table): void {
            $table->string('font_family', 32)->nullable()->after('accent_color');
            $table->string('heading_font_family', 32)->nullable()->after('font_family');
            $table->json('welcome_title')->nullable()->after('logo_path');
            $table->json('welcome_text')->nullable()->after('welcome_title');
            $table->string('welcome_image_path')->nullable()->after('welcome_text');
        });

        Schema::create('organization_domains', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('hostname', 253); // lowercase, punycode
            // Several organizations may claim a hostname, only the one proving DNS control verifies it:
            // a claim never blocks the real owner (no squatting) and reveals nothing about others.
            $table->string('verified_hostname', 253)->nullable()->storedAs("IF(status = 'verified', hostname, NULL)");
            $table->string('purpose', 16); // portal | visitor_web
            $table->string('status', 16); // pending | verified | failed | disabled
            $table->string('verification_token', 64);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->string('disabled_reason', 255)->nullable();
            $table->timestamps();
            $table->unique('verified_hostname');
            $table->unique(['organization_id', 'hostname']);
            $table->index(['organization_id', 'id']);
        });

        Schema::create('branded_apps', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->unsignedBigInteger('event_id')->nullable(); // locked to one event, or all events of the organization
            $table->string('key', 40)->unique();               // build flavour name, e.g. "rockfest"
            $table->string('app_name', 30);                     // name under the icon (store limit: 30)
            $table->string('store_name', 50)->nullable();
            $table->string('ios_bundle_id', 155)->nullable()->unique();
            $table->string('android_application_id', 150)->nullable()->unique();
            $table->string('publisher', 16)->default('eventos'); // eventos | organization (whose store account)
            $table->string('status', 16)->default('draft');      // draft | requested | in_progress | in_review | live | suspended | retired
            $table->string('status_reason', 255)->nullable();
            $table->string('icon_path')->nullable();             // per app; else the organization's app icon
            $table->char('splash_color', 7)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        Schema::create('branded_app_releases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('branded_app_id');
            $table->string('platform', 8);       // ios | android
            $table->string('version', 20);       // semver of the visitor app
            $table->unsignedInteger('build_number');
            $table->string('track', 16);         // internal | beta | production
            $table->string('status', 16);        // queued | building | submitted | released | failed | rejected
            $table->string('source_commit', 40)->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('ci_run_url', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['branded_app_id', 'platform', 'build_number']);
            $table->foreign(['organization_id', 'branded_app_id'])->references(['organization_id', 'id'])->on('branded_apps')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branded_app_releases');
        Schema::dropIfExists('branded_apps');
        Schema::dropIfExists('organization_domains');
        Schema::table('event_experiences', fn (Blueprint $table) => $table->dropColumn(['font_family', 'heading_font_family', 'welcome_title', 'welcome_text', 'welcome_image_path']));
        Schema::table('organization_brandings', fn (Blueprint $table) => $table->dropColumn([
            'font_family', 'heading_font_family', 'welcome_title', 'welcome_text', 'welcome_image_path',
            'app_icon_path', 'app_icon_updated_at', 'email_sender_name', 'email_reply_to', 'email_footer',
        ]));
    }
};
