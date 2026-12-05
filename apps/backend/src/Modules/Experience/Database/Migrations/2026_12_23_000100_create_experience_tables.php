<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 9: event experience (docs/EVENT-EXPERIENCE.md).
 *
 * Translatable text is stored as a JSON object per locale ({"nl": "...", "en": "..."}); the
 * locales an event offers and its default locale live in event_experiences. Every change bumps
 * event_experiences.content_version: the visitor app syncs its offline copy on that version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_experiences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id')->unique();
            $table->char('default_locale', 2)->default('nl');
            $table->json('locales');                                   // ["nl","en","fr"]
            $table->char('primary_color', 7)->nullable();              // event branding (falls back to the organization's)
            $table->char('accent_color', 7)->nullable();
            $table->string('logo_path')->nullable();
            $table->json('contact')->nullable();                       // email, phone, emergency_phone, website, address, socials
            $table->unsignedBigInteger('content_version')->default(1);
            $table->timestamp('content_updated_at', 6)->nullable();
            $table->timestamps();

            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        Schema::create('experience_stages', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->json('name');
            $table->json('description')->nullable();
            $table->char('color', 7)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'sort_order']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        Schema::create('experience_artists', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->string('name', 120);
            $table->json('bio')->nullable();
            $table->string('genre', 80)->nullable();
            $table->char('country', 2)->nullable();
            $table->string('image_path')->nullable();
            $table->json('links')->nullable();                         // website, instagram, spotify, youtube, …
            $table->boolean('published')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'name']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        Schema::create('experience_performances', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('artist_id');
            $table->unsignedBigInteger('stage_id');
            $table->dateTime('starts_at');                             // UTC
            $table->dateTime('ends_at');
            $table->json('title')->nullable();                         // e.g. "DJ-set", "Akoestisch"
            $table->json('description')->nullable();
            $table->string('status', 16)->default('scheduled');        // scheduled | cancelled
            $table->timestamp('changed_at')->nullable();               // last change of time, stage or status (shown in the app)
            $table->timestamps();

            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'starts_at']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
            $table->foreign(['organization_id', 'artist_id'])->references(['organization_id', 'id'])->on('experience_artists')->restrictOnDelete();
            $table->foreign(['organization_id', 'stage_id'])->references(['organization_id', 'id'])->on('experience_stages')->restrictOnDelete();
        });

        Schema::create('experience_faq_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->json('category')->nullable();
            $table->json('question');
            $table->json('answer');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('published')->default(true);
            $table->timestamps();

            $table->index(['event_id', 'sort_order']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        Schema::create('experience_info_pages', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->string('category', 32);                            // getting_there, opening_hours, tickets, …
            $table->json('title');
            $table->json('body');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('published')->default(true);
            $table->timestamps();

            $table->index(['event_id', 'sort_order']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        Schema::create('experience_news_posts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->json('title');
            $table->json('body');
            $table->boolean('pinned')->default(false);
            $table->timestamp('published_at')->nullable();             // null = draft; future = scheduled
            $table->unsignedBigInteger('push_notification_id')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['event_id', 'published_at']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        // Push: an app installation is not tied to an organization (one app, many events).
        Schema::create('push_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->char('secret_hash', 64);                           // sha256 of the device secret
            $table->string('platform', 16);                            // android | ios
            $table->text('token')->nullable();                          // FCM registration token (encrypted)
            $table->char('token_hash', 64)->nullable()->unique();
            $table->char('locale', 2)->default('nl');
            $table->string('app_version', 32)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('token_invalid_at')->nullable();         // reported unregistered by the provider
            $table->timestamps();
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->foreignId('push_device_id')->constrained('push_devices')->cascadeOnDelete();
            $table->boolean('news')->default(true);
            $table->boolean('program_changes')->default(true);
            $table->json('favorites')->nullable();                     // performance uuids
            $table->timestamps();

            $table->unique(['push_device_id', 'event_id']);
            $table->index(['event_id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        Schema::create('push_notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->string('kind', 24);                                // news | program_change | announcement
            $table->json('title');
            $table->json('body');
            $table->json('data')->nullable();                          // deep link: {type, id}
            $table->string('audience', 16);                            // all | favorites
            $table->uuid('performance_uuid')->nullable();
            $table->string('status', 16)->default('queued');           // queued | sent | failed
            $table->unsignedInteger('recipients')->default(0);
            $table->unsignedInteger('delivered')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_notifications');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('push_devices');
        Schema::dropIfExists('experience_news_posts');
        Schema::dropIfExists('experience_info_pages');
        Schema::dropIfExists('experience_faq_items');
        Schema::dropIfExists('experience_performances');
        Schema::dropIfExists('experience_artists');
        Schema::dropIfExists('experience_stages');
        Schema::dropIfExists('event_experiences');
    }
};
